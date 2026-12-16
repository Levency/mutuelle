<?php

namespace App\Services;

use App\Models\Fund;
use App\Models\Loan;
use App\Models\Setting;

class FundService
{
    /**
     * Solde de la caisse = total des entrées - total des sorties du journal.
     * (On ne se fie plus au "balance_after" de la dernière ligne : il devient
     * faux dès que plusieurs mouvements sont créés dans la même seconde.)
     */
    public function getGrossBalance(): float
    {
        $inflow  = (float) Fund::where('type', 'inflow')->sum('amount');
        $outflow = (float) Fund::where('type', 'outflow')->sum('amount');

        return round($inflow - $outflow, 2);
    }

    /**
     * Capital des prêts décaissés qui n'ont aucune sortie dans le journal
     * (prêts saisis directement "En cours"). Cet argent n'est plus en caisse.
     */
    public function getUnloggedDisbursements(): float
    {
        return (float) Loan::whereIn('status', ['active', 'repaid', 'defaulted'])
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('funds')
                    ->where('funds.type', 'outflow')
                    ->where('funds.reference_type', Loan::class)
                    ->whereColumn('funds.reference_id', 'loans.id');
            })
            ->sum('principal_amount');
    }

    /**
     * Argent réellement disponible en caisse pour prêter ou aider.
     * Les décaissements de prêts sont déjà des sorties du journal : on ne
     * retranche donc pas une seconde fois l'encours des prêts.
     */
    public function getAvailableBalance(): float
    {
        return max(0, round($this->getGrossBalance() - $this->getUnloggedDisbursements(), 2));
    }

    /**
     * Vérifie si le fonds peut supporter le montant demandé.
     *
     * @param float  $amount  Montant demandé
     * @param string $type    'loan' ou 'help'
     */
    public function canApprove(float $amount, string $type = 'loan'): bool
    {
        $available = $this->getAvailableBalance();

        // Marge de sécurité configurable (% du montant demandé)
        $marginRate = match($type) {
            'loan' => (float) Setting::get('loan_fund_margin', 20) / 100,
            'help' => (float) Setting::get('help_fund_margin', 10) / 100,
            default => 0.20,
        };

        $required = $amount * (1 + $marginRate);

        return $available >= $required;
    }

    /**
     * Retourne un message explicatif si les fonds sont insuffisants.
     */
    public function getInsufficientFundsMessage(float $amount, string $type = 'loan'): string
    {
        $available = $this->getAvailableBalance();
        $margin    = match($type) {
            'loan' => (float) Setting::get('loan_fund_margin', 20),
            'help' => (float) Setting::get('help_fund_margin', 10),
            default => 20,
        };
        $required = $amount * (1 + $margin / 100);

        return sprintf(
            'Fonds insuffisants. Disponible : %s $ | Requis (avec marge %d%%) : %s $',
            number_format($available, 2),

            $margin,
            number_format($required, 2)
        );
    }

    /**
     * Enregistre un mouvement de fonds et met à jour le solde.
     */
    public function logMovement(string $type, float $amount, string $description, $reference = null): \App\Models\Fund
    {
        // balance_after est calculé par le modèle Fund
        return \App\Models\Fund::create([
            'type'           => $type,
            'amount'         => $amount,
            'description'    => $description,
            'reference_type' => $reference ? get_class($reference) : null,
            'reference_id'   => $reference?->id,
        ]);
    }
}
