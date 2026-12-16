<?php

namespace App\Filament\Resources;

use App\Filament\Resources\LoanResource\Pages;
use App\Models\Loan;
use App\Models\Setting;
use App\Services\FundService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class LoanResource extends Resource
{
    protected static ?string $model = Loan::class;
    protected static ?string $navigationIcon = 'heroicon-o-credit-card';
    protected static ?string $navigationGroup = 'Prêts';
    protected static ?string $navigationLabel = 'Prêts';
    protected static ?string $modelLabel = 'Prêt';
    protected static ?string $pluralModelLabel = 'Prêts';
    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        return $form->schema([

            Forms\Components\Section::make('Demande de Prêt')
                ->schema([
                    Forms\Components\Select::make('member_id')
                        ->label('Membre')
                        ->relationship('member', 'member_number')
                        ->getOptionLabelFromRecordUsing(fn($record) => "{$record->member_number} — {$record->full_name}")
                        ->searchable()
                        ->preload()
                        ->required()
                        ->live()
                        ->helperText(function (Get $get): string {
                            $text   = '💰 Fonds disponible : ' . number_format(app(FundService::class)->getAvailableBalance(), 2) . ' $';
                            $member = \App\Models\Member::find($get('member_id'));
                            if ($member) {
                                $text .= ' | Cotisé : ' . number_format($member->total_contributed, 2)
                                    . ' $ | Prêt max (x' . Setting::get('max_loan_multiplier', 3) . ') : '
                                    . number_format($member->max_loan_amount, 2) . ' $';
                            }
                            return $text;
                        }),

                    Forms\Components\Select::make('status')
                        ->label('Statut')
                        ->options([
                            'pending'   => 'En attente',
                            'active'    => 'En cours',
                            'repaid'    => 'Remboursé',
                            'defaulted' => 'En défaut',
                            'rejected'  => 'Rejeté',
                        ])
                        ->default('pending')
                        ->required(),
                ])->columns(2),

            Forms\Components\Section::make('Calculateur de Prêt')
                ->description('Taux dégressif : le capital est remboursé par parts égales et l\'intérêt de chaque mois est calculé sur le capital restant dû (taux annuel ÷ 12). Les mensualités diminuent chaque mois.')
                ->schema([
                    Forms\Components\TextInput::make('principal_amount')
                        ->label('Capital demandé ($)')
                        ->numeric()
                        ->required()
                        ->minValue(1)
                        ->rule(fn(Get $get) => function (string $attribute, $value, \Closure $fail) use ($get) {
                            $member = \App\Models\Member::find($get('member_id'));
                            if (! $member) return;
                            $max = $member->max_loan_amount;
                            if ((float) $value > $max) {
                                $fail('Le montant dépasse le plafond du membre : '
                                    . Setting::get('max_loan_multiplier', 3) . ' x ' . number_format($member->total_contributed, 2)
                                    . ' $ cotisés = ' . number_format($max, 2) . ' $ maximum.');
                            }
                        })
                        ->live(debounce: 500)
                        ->afterStateUpdated(fn(Get $get, Set $set) => self::recalculate($get, $set)),

                    Forms\Components\TextInput::make('interest_rate')
                        ->label('Taux d\'intérêt annuel dégressif (%)')
                        ->numeric()
                        ->default(fn() => Setting::get('default_loan_interest_rate', 10))
                        ->minValue(0)
                        ->live(debounce: 500)
                        ->afterStateUpdated(fn(Get $get, Set $set) => self::recalculate($get, $set)),

                    Forms\Components\TextInput::make('term_months')
                        ->label('Durée (mois)')
                        ->numeric()
                        ->default(12)
                        ->minValue(1)
                        ->live(debounce: 500)
                        ->afterStateUpdated(fn(Get $get, Set $set) => self::recalculate($get, $set)),

                    Forms\Components\Placeholder::make('fund_check')
                        ->label('✅ Vérification des Fonds')
                        ->content(function (Get $get): string {
                            $amount    = floatval($get('principal_amount') ?? 0);
                            $service   = app(FundService::class);
                            $available = $service->getAvailableBalance();
                            if ($amount <= 0) return "Saisissez un montant pour vérifier.";
                            if ($service->canApprove($amount, 'loan')) {
                                return "✅ Fonds suffisants — Disponible : " . number_format($available, 2) . " $";
                            }
                            return "❌ " . $service->getInsufficientFundsMessage($amount, 'loan');
                        }),

                    Forms\Components\Placeholder::make('total_display')
                        ->label('💰 Total à rembourser')
                        ->content(function (Get $get): string {
                            $rows = self::previewInstallments($get);
                            if (! $rows) return '–';
                            $interest = array_sum(array_column($rows, 'interest'));
                            return number_format(array_sum(array_column($rows, 'amount')), 2) . ' (dont intérêts : ' . number_format($interest, 2) . ')';
                        }),

                    Forms\Components\Placeholder::make('monthly_payment')
                        ->label('📅 Mensualités dégressives')
                        ->content(function (Get $get): string {
                            $rows = self::previewInstallments($get);
                            if (! $rows) return '–';
                            $first = $rows[0]['amount'];
                            $last  = end($rows)['amount'];
                            return count($rows) === 1
                                ? number_format($first, 2) . ' (1 mois)'
                                : '1er mois : ' . number_format($first, 2) . ' → dernier mois : ' . number_format($last, 2);
                        }),
                ])->columns(3),

            Forms\Components\Section::make('Dates')
                ->schema([
                    Forms\Components\DatePicker::make('loan_date')
                        ->label('Date du prêt')
                        ->default(now())
                        ->maxDate(now())
                        ->required(),

                    Forms\Components\DatePicker::make('disbursement_date')
                        ->label('Date de décaissement')
                        ->live()
                        ->afterStateUpdated(fn(Get $get, Set $set) => self::recalculate($get, $set)),
                    
                    Forms\Components\DatePicker::make('due_date')
                        ->label('Date d\'échéance finale')
                        ->readonly()
                        ->helperText('Calculée automatiquement selon la durée.'),
                ])->columns(3),

        ]);
    }

    protected static function previewInstallments(Get $get): array
    {
        $principal = floatval($get('principal_amount') ?? 0);
        $months    = intval($get('term_months') ?? 0);
        if ($principal <= 0 || $months <= 0) return [];

        return Loan::degressiveInstallments($principal, floatval($get('interest_rate') ?? 0), $months);
    }

    protected static function recalculate(Get $get, Set $set): void
    {
        // Le total et le solde sont calculés par le modèle Loan (taux dégressif) ;
        // ici on met seulement à jour la date d'échéance affichée.
        $months    = intval($get('term_months') ?? 0);
        $startDate = $get('disbursement_date');
        if ($startDate && $months > 0) {
            $set('due_date', \Carbon\Carbon::parse($startDate)->addMonths($months)->format('Y-m-d'));
        }
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')->label('#')->sortable(),
                Tables\Columns\TextColumn::make('loan_date')->label('Date du prêt')->date('d/m/Y')->sortable(),
                Tables\Columns\TextColumn::make('member.full_name')
                    ->label('Membre')
                    ->searchable(query: fn(\Illuminate\Database\Eloquent\Builder $query, string $search) => $query->whereHas('member', fn($q) => $q->searchByName($search)))
                    ->sortable(query: fn(\Illuminate\Database\Eloquent\Builder $query, string $direction) => $query->orderBy(
                        \App\Models\Member::select('last_name')->whereColumn('members.id', 'loans.member_id'), $direction)),
                Tables\Columns\TextColumn::make('principal_amount')->label('Capital')->numeric(decimalPlaces: 2)->suffix(' ' . \App\Models\Setting::get('currency', 'Gourdes')),
                Tables\Columns\TextColumn::make('interest_rate')->label('Taux')->suffix('%'),
                Tables\Columns\TextColumn::make('term_months')->label('Durée')->suffix(' mois'),
                Tables\Columns\TextColumn::make('total_to_repay')->label('Total')->numeric(decimalPlaces: 2)->suffix(' ' . \App\Models\Setting::get('currency', 'Gourdes')),
                Tables\Columns\TextColumn::make('balance_remaining')->label('Restant')->numeric(decimalPlaces: 2)->suffix(' ' . \App\Models\Setting::get('currency', 'Gourdes'))
                    ->color(fn($state) => $state > 0 ? 'danger' : 'success'),
                Tables\Columns\TextColumn::make('repayment_progress')
                    ->label('Progression')
                    ->getStateUsing(function ($record) {
                        if ($record->total_to_repay <= 0) return '—';
                        $paid = $record->total_to_repay - $record->balance_remaining;
                        $pct  = round(($paid / $record->total_to_repay) * 100);
                        return "{$pct}%";
                    }),
                Tables\Columns\TextColumn::make('status')
                    ->label('Statut')
                    ->badge()
                    ->color(fn($state) => match($state) {
                        'pending'   => 'warning',
                        'active'    => 'success',
                        'repaid'    => 'gray',
                        'defaulted' => 'danger',
                        'rejected'  => 'info',
                        default     => 'gray',
                    })
                    ->formatStateUsing(fn($state) => match($state) {
                        'pending'   => 'En attente',
                        'active'    => 'En cours',
                        'repaid'    => 'Remboursé',
                        'defaulted' => 'En défaut',
                        'rejected'  => 'Rejeté',
                        default     => $state,
                    }),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'pending'   => 'En attente',
                        'active'    => 'En cours',
                        'repaid'    => 'Remboursé',
                        'defaulted' => 'En défaut',
                    ]),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),

                Tables\Actions\Action::make('approve')
                    ->label('Approuver')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->modalHeading('Approuver et décaisser le prêt')
                    ->visible(fn($record) => $record->status === 'pending')
                    ->form([
                        Forms\Components\DatePicker::make('disbursement_date')
                            ->label('Date de décaissement')
                            ->default(fn($record) => $record->disbursement_date ?? $record->loan_date ?? now())
                            ->maxDate(now())
                            ->required(),
                    ])
                    ->action(function ($record, array $data) {
                        $service = app(FundService::class);

                        $max = $record->member->max_loan_amount;
                        if ((float) $record->principal_amount > $max) {
                            Notification::make()
                                ->title('Plafond du membre dépassé')
                                ->body('Montant demandé : ' . number_format($record->principal_amount, 2)
                                    . ' $ | Maximum autorisé (' . Setting::get('max_loan_multiplier', 3) . ' x cotisations) : '
                                    . number_format($max, 2) . ' $')
                                ->danger()
                                ->send();
                            return;
                        }

                        if (!$service->canApprove($record->principal_amount, 'loan')) {
                            Notification::make()
                                ->title('Fonds insuffisants')
                                ->body($service->getInsufficientFundsMessage($record->principal_amount, 'loan'))
                                ->danger()
                                ->send();
                            return;
                        }

                        $disbursement = \Carbon\Carbon::parse($data['disbursement_date']);
                        // Prêt pas encore décaissé : on applique le taux dégressif
                        $total = Loan::degressiveTotal((float) $record->principal_amount, (float) $record->interest_rate, (int) $record->term_months);
                        $record->update([
                            'status'            => 'active',
                            'total_to_repay'    => $total,
                            'balance_remaining' => $total,
                            'disbursement_date' => $disbursement,
                            'due_date'          => $disbursement->copy()->addMonths((int) $record->term_months ?: 1),
                        ]);
                        // L'échéancier et la sortie de caisse sont créés par le modèle Loan

                        Notification::make()->title('Prêt approuvé et décaissé')->success()->send();
                    }),

                Tables\Actions\Action::make('reject')
                    ->label('Rejeter')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn($record) => $record->status === 'pending')
                    ->action(function ($record) {
                        $record->update(['status' => 'rejected']);
                        Notification::make()->title('Prêt rejeté')->danger()->send();
                    }),

                Tables\Actions\Action::make('add_repayment')
                    ->label('Rembourser')
                    ->icon('heroicon-o-banknotes')
                    ->color('info')
                    ->visible(fn($record) => $record->status === 'active')
                    ->form([
                        Forms\Components\Placeholder::make('info')
                            ->label('Solde restant')
                            ->content(fn($record) => number_format($record->balance_remaining, 2) . ' ' . Setting::get('currency', 'Gourdes')),
                        Forms\Components\TextInput::make('amount_paid')
                            ->label('Montant remboursé (' . Setting::get('currency', 'Gourdes') . ')')
                            ->numeric()
                            ->required()
                            ->minValue(1),
                        Forms\Components\DatePicker::make('payment_date')
                            ->label('Date du paiement')
                            ->default(now())
                            ->required(),
                        Forms\Components\Textarea::make('notes')
                            ->label('Notes')
                            ->rows(2),
                    ])
                    ->action(function ($record, array $data) {
                        $repayment = $record->repayments()->create([
                            'amount_paid'  => $data['amount_paid'],
                            'payment_date' => $data['payment_date'],
                            'notes'        => $data['notes'] ?? null,
                        ]);

                        // Note: Le solde du prêt et son statut sont mis à jour automatiquement 
                        // par le "boot method" du modèle LoanRepayment lors de la création.

                        // Enregistrer l'entrée dans la caisse
                        app(FundService::class)->logMovement(
                            'inflow',
                            $data['amount_paid'],
                            "Remboursement prêt #{$record->id} — {$record->member->full_name}",
                            $repayment
                        );

                        Notification::make()
                            ->title('Remboursement enregistré')
                            ->body('Le solde du prêt a été mis à jour.')
                            ->success()
                            ->send();
                    }),
            ])
            ->defaultSort('loan_date', 'desc');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Détails du Prêt')
                ->description('Informations générales et financières du prêt')
                ->icon('heroicon-o-credit-card')
                ->schema([
                    Infolists\Components\Grid::make(3)
                        ->schema([
                            Infolists\Components\TextEntry::make('member.full_name')->label('Membre')->icon('heroicon-m-user'),
                            Infolists\Components\TextEntry::make('principal_amount')->label('Capital')->numeric(decimalPlaces: 2)->suffix(' ' . \App\Models\Setting::get('currency', 'Gourdes'))->icon('heroicon-m-currency-dollar'),
                            Infolists\Components\TextEntry::make('interest_rate')->label('Taux d\'intérêt')->suffix('%')->icon('heroicon-m-receipt-percent'),
                            Infolists\Components\TextEntry::make('term_months')->label('Durée')->suffix(' mois')->icon('heroicon-m-clock'),
                            Infolists\Components\TextEntry::make('total_to_repay')->label('Total à rembourser')->numeric(decimalPlaces: 2)->suffix(' ' . \App\Models\Setting::get('currency', 'Gourdes'))->icon('heroicon-m-banknotes'),
                            Infolists\Components\TextEntry::make('balance_remaining')->label('Solde restant')->numeric(decimalPlaces: 2)->suffix(' ' . \App\Models\Setting::get('currency', 'Gourdes'))->icon('heroicon-m-scale'),
                            Infolists\Components\TextEntry::make('status')->label('Statut')->badge()->icon('heroicon-m-check-badge'),
                            Infolists\Components\TextEntry::make('loan_date')->label('Date du prêt')->date('d/m/Y')->icon('heroicon-m-calendar'),
                            Infolists\Components\TextEntry::make('disbursement_date')->label('Décaissement')->date('d/m/Y')->icon('heroicon-m-calendar'),
                            Infolists\Components\TextEntry::make('due_date')->label('Échéance')->date('d/m/Y')->icon('heroicon-m-calendar-days'),
                        ]),
                ])->collapsible(),
        ]);
    }

    public static function getRelations(): array
    {
        return [
            LoanResource\RelationManagers\RepaymentsRelationManager::class,
            LoanResource\RelationManagers\SchedulesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListLoans::route('/'),
            'create' => Pages\CreateLoan::route('/create'),
            'view'   => Pages\ViewLoan::route('/{record}'),
            'edit'   => Pages\EditLoan::route('/{record}/edit'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $pending = static::getModel()::where('status', 'pending')->count();
        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string { return 'warning'; }
}
