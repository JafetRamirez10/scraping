<?php

declare(strict_types=1);

namespace App\Filament\Resources\ProspectResource\Pages;

use App\Actions\Prospecting\SetProspectEmailStepAction;
use App\Actions\Prospecting\SetProspectOutcomeAction;
use App\Enums\ProspectOutcome;
use App\Filament\Resources\ProspectResource;
use App\Models\Prospect;
use Filament\Actions;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewProspect extends ViewRecord
{
    protected static string $resource = ProspectResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('outcome')
                ->label('Seguimiento')
                ->icon('heroicon-o-flag')
                ->modalHeading('Seguimiento del prospecto')
                ->modalDescription('Contrata, no interesa y se realizó la reunión detienen los correos pendientes. Responde mensaje y solicita reunión no los detienen.')
                ->modalSubmitActionLabel('Guardar')
                ->fillForm(fn (): array => [
                    'outcome' => $this->getRecord()->outcome?->value,
                ])
                ->form([
                    Forms\Components\Select::make('outcome')
                        ->label('Resultado')
                        ->options(collect(ProspectOutcome::cases())->mapWithKeys(
                            fn (ProspectOutcome $case) => [$case->value => $case->getLabel()]
                        )->all())
                        ->placeholder('Sin seguimiento')
                        ->native(false),
                ])
                ->action(function (array $data): void {
                    /** @var Prospect $prospect */
                    $prospect = $this->getRecord();
                    $outcome = filled($data['outcome'] ?? null)
                        ? ProspectOutcome::from((string) $data['outcome'])
                        : null;

                    app(SetProspectOutcomeAction::class)->execute($prospect, $outcome);

                    Notification::make()
                        ->title('Seguimiento actualizado')
                        ->success()
                        ->send();

                    $this->redirect(ProspectResource::getUrl('view', ['record' => $prospect]));
                }),
            Actions\Action::make('emailSteps')
                ->label('Pasos')
                ->icon('heroicon-o-adjustments-horizontal')
                ->modalHeading('Pasos de este prospecto')
                ->modalDescription('Por defecto los tres pasos están activos. Si apagas el paso 2, el paso 3 también queda apagado. Un paso ya enviado no se cancela.')
                ->modalSubmitActionLabel('Guardar')
                ->fillForm(fn (): array => [
                    'step_1_active' => ! (bool) $this->getRecord()->disable_step_1,
                    'step_2_active' => ! (bool) $this->getRecord()->disable_step_2,
                    'step_3_active' => ! $this->getRecord()->isStepDisabled(3),
                ])
                ->form([
                    Forms\Components\Toggle::make('step_1_active')
                        ->label('Paso 1 activo')
                        ->default(true)
                        ->helperText('Encendido: se envía si está pendiente.'),
                    Forms\Components\Toggle::make('step_2_active')
                        ->label('Paso 2 activo')
                        ->default(true)
                        ->live()
                        ->afterStateUpdated(function (Set $set, bool $state): void {
                            if (! $state) {
                                $set('step_3_active', false);
                            }
                        })
                        ->helperText('Encendido: se envía o se programa. Apagado: no sale para este prospecto y apaga el paso 3.'),
                    Forms\Components\Toggle::make('step_3_active')
                        ->label('Paso 3 activo')
                        ->default(true)
                        ->disabled(fn (Get $get): bool => ! $get('step_2_active'))
                        ->dehydrated()
                        ->helperText('Encendido: se envía o se programa. Si el paso 2 está apagado, este paso también queda apagado.'),
                ])
                ->action(function (array $data): void {
                    /** @var Prospect $prospect */
                    $prospect = $this->getRecord();
                    $disableStep2 = ! (bool) ($data['step_2_active'] ?? true);

                    app(SetProspectEmailStepAction::class)->sync(
                        $prospect,
                        ! (bool) ($data['step_1_active'] ?? true),
                        $disableStep2,
                        $disableStep2 || ! (bool) ($data['step_3_active'] ?? true),
                    );

                    Notification::make()
                        ->title('Pasos actualizados para este prospecto')
                        ->success()
                        ->send();

                    $this->redirect(ProspectResource::getUrl('view', ['record' => $prospect]));
                }),
        ];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Prospecto')->schema([
                TextEntry::make('company_name')->label('Empresa'),
                TextEntry::make('email'),
                TextEntry::make('category.name')->label('Categoría'),
                TextEntry::make('website_url')->label('Sitio web')->url(fn ($record) => $record->website_url),
                TextEntry::make('status')->badge(),
                TextEntry::make('sequence.cancel_reason')->label('Motivo de cierre')->badge()->placeholder('—'),
                TextEntry::make('outcome')->label('Seguimiento')->badge()->placeholder('—'),
                TextEntry::make('email_quality')->label('Calidad'),
                TextEntry::make('email_source')->label('Fuente'),
                IconEntry::make('step_1_active')
                    ->label('Paso 1 activo')
                    ->state(fn (Prospect $record): bool => ! $record->disable_step_1)
                    ->boolean(),
                IconEntry::make('step_2_active')
                    ->label('Paso 2 activo')
                    ->state(fn (Prospect $record): bool => ! $record->disable_step_2)
                    ->boolean(),
                IconEntry::make('step_3_active')
                    ->label('Paso 3 activo')
                    ->state(fn (Prospect $record): bool => ! $record->isStepDisabled(3))
                    ->boolean(),
            ])->columns(2),
            Section::make('Correos enviados')->schema([
                RepeatableEntry::make('emails')
                    ->label('')
                    ->schema([
                        TextEntry::make('step')->label('Paso'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('personalized_by_ai')
                            ->label('Origen')
                            ->badge()
                            ->formatStateUsing(fn ($state) => $state ? 'IA' : 'Plantilla')
                            ->color(fn ($state) => $state ? 'success' : 'gray'),
                        TextEntry::make('rendered_subject')->label('Asunto enviado')->placeholder('—'),
                        TextEntry::make('scheduled_at')->dateTime()->label('Programado'),
                        TextEntry::make('sent_at')->dateTime()->label('Enviado'),
                        TextEntry::make('opened_at')->dateTime()->label('Abierto'),
                        TextEntry::make('clicked_at')->dateTime()->label('Clic'),
                        TextEntry::make('rendered_body_html')
                            ->label('Cuerpo enviado')
                            ->html()
                            ->columnSpanFull()
                            ->placeholder('—'),
                    ])
                    ->columns(3),
            ]),
        ]);
    }
}
