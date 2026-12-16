<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Loan extends Model
{
    use HasFactory;

    protected $fillable = [
        'member_id',
        'principal_amount',
        'interest_rate',
        'term_months',
        'total_to_repay',
        'balance_remaining',
        'status',
        'loan_date',
        'disbursement_date',
        'due_date',
    ];

    protected $casts = [
        'principal_amount' => 'decimal:2',
        'interest_rate' => 'decimal:2',
        'total_to_repay' => 'decimal:2',
        'balance_remaining' => 'decimal:2',
        'loan_date' => 'date',
        'disbursement_date' => 'date',
        'due_date' => 'date',
    ];

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function repayments(): HasMany
    {
        return $this->hasMany(LoanRepayment::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(LoanSchedule::class);
    }


    public function validations(): MorphMany
    {
        return $this->morphMany(Validation::class, 'valuable');
    }

    /**
     * Tableau d'amortissement à taux dégressif.
     *
     * Le capital est remboursé par parts égales ; l'intérêt de chaque mois est
     * calculé sur le capital restant dû (taux annuel / 12). Les mensualités
     * diminuent donc au fil du temps.
     *
     * @return array<int, array{principal: float, interest: float, amount: float, remaining: float}>
     */
    public static function degressiveInstallments(float $principal, float $annualRate, int $months): array
    {
        $months      = max(1, $months);
        $monthlyRate = max(0, $annualRate) / 100 / 12;
        $basePart    = round($principal / $months, 2);
        $remaining   = round($principal, 2);
        $rows        = [];

        for ($i = 1; $i <= $months; $i++) {
            $interest = round($remaining * $monthlyRate, 2);
            $part     = $i === $months ? $remaining : min($basePart, $remaining);
            $remaining = round($remaining - $part, 2);

            $rows[] = [
                'principal' => $part,
                'interest'  => $interest,
                'amount'    => round($part + $interest, 2),
                'remaining' => $remaining,
            ];
        }

        return $rows;
    }

    /**
     * Total à rembourser (capital + intérêts dégressifs).
     */
    public static function degressiveTotal(float $principal, float $annualRate, int $months): float
    {
        return round(array_sum(array_column(self::degressiveInstallments($principal, $annualRate, $months), 'amount')), 2);
    }

    public function repaidAmount(): float
    {
        return (float) $this->repayments()->sum('amount_paid');
    }

    /**
     * Prêt passé "En cours" : s'assure qu'il a une date de décaissement,
     * un échéancier et une sortie dans le journal de caisse (une seule fois).
     */
    public function ensureDisbursed(): void
    {
        if ($this->status !== 'active') return;

        if (! $this->disbursement_date) {
            $start = \Carbon\Carbon::parse($this->loan_date ?? now());
            $this->disbursement_date = $start;
            $this->due_date          = $start->copy()->addMonths((int) $this->term_months ?: 1);
            $this->saveQuietly();
        }

        if (! $this->schedules()->exists()) {
            $this->generateSchedules();
        }

        $alreadyLogged = Fund::where('type', 'outflow')
            ->where('reference_type', self::class)
            ->where('reference_id', $this->id)
            ->exists();

        if (! $alreadyLogged) {
            app(\App\Services\FundService::class)->logMovement(
                'outflow',
                (float) $this->principal_amount,
                "Décaissement prêt #{$this->id} — {$this->member->full_name}",
                $this
            );
        }
    }

    public function generateSchedules(): void
    {
        $this->schedules()->delete();

        $term      = (int) $this->term_months ?: 1;
        $startDate = $this->disbursement_date ? \Carbon\Carbon::parse($this->disbursement_date) : now();
        $installments = self::degressiveInstallments((float) $this->principal_amount, (float) $this->interest_rate, $term);
        $degressiveTotal = round(array_sum(array_column($installments, 'amount')), 2);

        // Les anciens prêts (calculés en intérêt simple) déjà en cours gardent
        // leur total : on répartit ce total en parts égales pour ne pas modifier
        // les montants convenus. Les prêts neufs suivent le taux dégressif.
        $isLegacy = $this->status !== 'pending'
            && (float) $this->total_to_repay > 0
            && abs((float) $this->total_to_repay - $degressiveTotal) > 0.01;

        if ($isLegacy) {
            $total = (float) $this->total_to_repay;
            $base  = round($total / $term, 2);
            $amounts = [];
            for ($i = 1; $i <= $term; $i++) {
                $amounts[] = $i === $term ? round($total - $base * ($term - 1), 2) : $base;
            }
        } else {
            $amounts = array_column($installments, 'amount');
            if (abs((float) $this->total_to_repay - $degressiveTotal) > 0.01) {
                $this->total_to_repay    = $degressiveTotal;
                $this->balance_remaining = max(0, round($degressiveTotal - $this->repaidAmount(), 2));
                $this->saveQuietly();
            }
        }

        foreach ($amounts as $index => $amount) {
            $this->schedules()->create([
                'due_date'   => $startDate->copy()->addMonths($index + 1),
                'amount_due' => $amount,
                'status'     => 'pending',
            ]);
        }

        // Ré-imputer les remboursements déjà reçus sur le nouvel échéancier
        if ($this->repayments()->exists()) {
            $this->recalculateSchedules();
        }
    }

    public function recalculateSchedules(): void
    {
        // 1. Remise à zéro de l'échéancier
        $this->schedules()->update([
            'amount_paid' => 0,
            'status' => 'pending'
        ]);
        
        // 2. Réinitialisation du solde de calcul
        $totalToRepay = (float) $this->total_to_repay;
        $runningBalance = $totalToRepay;
        
        // 3. Traiter chaque remboursement dans l'ordre chronologique
        $repayments = $this->repayments()->orderBy('payment_date')->get();
        
        foreach ($repayments as $repayment) {
            $amountToDistribute = (float) $repayment->amount_paid;
            $runningBalance -= $amountToDistribute;
            
            // Trouver les échéances non encore payées
            $unpaidSchedules = $this->schedules()
                ->where('status', '!=', 'paid')
                ->orderBy('due_date', 'asc')
                ->get();
                
            foreach ($unpaidSchedules as $schedule) {
                if ($amountToDistribute <= 0) break;
                
                $due = (float) $schedule->amount_due;
                $alreadyPaid = (float) $schedule->amount_paid;
                $needed = $due - $alreadyPaid;
                
                if ($amountToDistribute >= $needed) {
                    $schedule->amount_paid = $due;
                    $schedule->status = 'paid';
                    $amountToDistribute -= $needed;
                } else {
                    $schedule->amount_paid += $amountToDistribute;
                    $schedule->status = 'partial';
                    $amountToDistribute = 0;
                }
                $schedule->save();
            }
        }
        
        // 4. Mise à jour finale du prêt
        $this->balance_remaining = round(max(0, $runningBalance), 2);
        if ($this->balance_remaining <= 0) {
            $this->status = 'repaid';
        } elseif ($this->status === 'repaid') {
            $this->status = 'active';
        }
        
        $this->save();
    }


    public static function boot()
    {
        parent::boot();

        static::creating(function (Loan $loan) {
            $loan->loan_date ??= now()->toDateString();
            $loan->total_to_repay    = self::degressiveTotal((float) $loan->principal_amount, (float) $loan->interest_rate, (int) $loan->term_months);
            $loan->balance_remaining = $loan->total_to_repay;
        });

        // Modification des conditions d'un prêt existant : on recalcule le total
        // et le solde en tenant compte des remboursements déjà effectués.
        static::updating(function (Loan $loan) {
            if ($loan->isDirty(['principal_amount', 'interest_rate', 'term_months'])) {
                $loan->total_to_repay    = self::degressiveTotal((float) $loan->principal_amount, (float) $loan->interest_rate, (int) $loan->term_months);
                $loan->balance_remaining = max(0, round($loan->total_to_repay - $loan->repaidAmount(), 2));
            }

            if ($loan->isDirty(['disbursement_date', 'term_months']) && $loan->disbursement_date) {
                $loan->due_date = \Carbon\Carbon::parse($loan->disbursement_date)->addMonths((int) $loan->term_months ?: 1);
            }
        });

        static::created(function (Loan $loan) {
            // Prêt saisi directement "En cours" (ex. prêt déjà accordé)
            $loan->ensureDisbursed();
        });

        static::updated(function (Loan $loan) {
            $termsChanged = $loan->wasChanged(['principal_amount', 'interest_rate', 'term_months', 'disbursement_date']);
            $justActivated = $loan->wasChanged('status')
                && $loan->status === 'active'
                && in_array($loan->getOriginal('status'), ['pending', 'rejected', null], true);

            // Pendant l'événement "updated", Laravel n'a pas encore synchronisé
            // les valeurs d'origine : sans cela, une sauvegarde imbriquée
            // relancerait cet événement en boucle.
            $loan->syncOriginal();

            if ($justActivated) {
                $loan->ensureDisbursed();
            } elseif ($termsChanged && $loan->schedules()->exists()) {
                $loan->generateSchedules();
            }
        });
    }

}
