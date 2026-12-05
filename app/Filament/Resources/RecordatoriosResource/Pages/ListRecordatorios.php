<?php

namespace App\Filament\Resources\RecordatoriosResource\Pages;

use App\Enums\EstadosTurno;
use App\Enums\Roles;
use App\Filament\Resources\PacienteResource;
use App\Filament\Resources\RecordatoriosResource;
use App\Models\Turno;
use App\Services\WhatsAppException;
use App\Services\WhatsAppService;
use Carbon\Carbon;
use Closure;
use Filament\Actions\Action as HeaderAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Enums\MaxWidth;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Actions\Action as TableAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class ListRecordatorios extends ListRecords
{
    protected static string $resource = RecordatoriosResource::class;

    // QR (data URL) del modal "Vincular WhatsApp"; se refresca por polling porque WhatsApp lo rota.
    public ?string $qrVinculacion = null;

    // No usar emojis en los mensajes de WhatsApp: el redirect de wa.me/api.whatsapp.com
    // corrompe ciertos emojis (los reemplaza por U+FFFD) antes de que el chat los reciba,
    // y no depende de nuestro código (probado con urlencode, rawurlencode y sin pasar por wa.me).
    private const DIRECCION_CONSULTORIO = 'Conesa 849, timbre 4F, Muñiz.';
    private const INSTRUCCION_TIMBRE = 'Al llegar, toque el timbre para que puedan bajar a abrirle.';
    private const FIRMA_CONSULTORIO = '*Consultorio Monti.*';

    private static function medicoNombreCompleto(?\App\Models\User $medico): string
    {
        if (! $medico) {
            return '';
        }

        $nombre = trim("{$medico->name} {$medico->surname}");
        $especialidad = $medico->especialidad ? " ({$medico->especialidad})" : '';

        return "Dra. {$nombre}{$especialidad}";
    }

    /**
     * Acción base para los mensajes de WhatsApp: abre un modal con el mensaje
     * precargado y editable. "Enviar por WhatsApp" abre WhatsApp con el texto final;
     * "Enviar directo" lo manda por el gateway propio sin salir del sistema.
     * Ambos botones ejecutan el mismo ->action(): el directo llega con $arguments['directo'].
     */
    private static function accionWhatsApp(string $nombre): TableAction
    {
        return TableAction::make($nombre)
            ->iconButton()
            ->modalWidth(MaxWidth::TwoExtraLarge)
            ->modalSubmitActionLabel('Enviar por WhatsApp')
            ->extraModalFooterActions(function (TableAction $action, Turno $record): array {
                $whatsApp = app(WhatsAppService::class);

                if (! $whatsApp->isConfigured() || ! $record->medico_id) {
                    return [];
                }

                $motivo = static::motivoNoEnvioDirecto($record->medico_id);

                return [
                    $action->makeModalSubmitAction('enviarDirecto', arguments: ['directo' => true])
                        ->label('Enviar directo')
                        ->icon('heroicon-o-paper-airplane')
                        ->color('success')
                        ->disabled($motivo !== null)
                        ->tooltip($motivo ? "{$motivo} Usá \"Enviar por WhatsApp\"." : null),
                ];
            })
            ->form([
                Hidden::make('token'),
                Textarea::make('mensaje')
                    ->label('Mensaje')
                    ->helperText('Podés editarlo antes de enviar. Los *asteriscos* marcan negrita en WhatsApp.')
                    ->rows(14)
                    ->required(),
                Placeholder::make('uso_whatsapp_directo')
                    ->hiddenLabel()
                    ->visible(fn (?Turno $record) => $record?->medico_id && app(WhatsAppService::class)->isConfigured())
                    ->content(fn (Turno $record) => static::textoUso(app(WhatsAppService::class)->uso($record->medico_id))),
            ]);
    }

    /**
     * Por qué no se puede usar "Enviar directo" con el número del médico, o null si se puede.
     */
    private static function motivoNoEnvioDirecto(int $medicoId): ?string
    {
        $whatsApp = app(WhatsAppService::class);

        if (! $whatsApp->status($medicoId)['connected']) {
            return 'El WhatsApp directo de este médico no está vinculado o está desconectado.';
        }

        return $whatsApp->motivoLimite($medicoId);
    }

    /**
     * @param  array{hora: int, dia: int, limite_hora: int, limite_dia: int, restantes_hora: int, restantes_dia: int}  $uso
     */
    private static function textoUso(array $uso): string
    {
        return "Envío directo: quedan {$uso['restantes_hora']} de {$uso['limite_hora']} esta hora y {$uso['restantes_dia']} de {$uso['limite_dia']} hoy.";
    }

    /**
     * Envía el mensaje del modal (directo o abriendo WhatsApp) y recién después
     * aplica el efecto sobre el turno. Si el envío directo falla, no marca nada
     * y deja el modal abierto para poder usar "Enviar por WhatsApp".
     */
    private function enviarWhatsApp(TableAction $action, Turno $record, array $data, array $arguments, ?Closure $efecto = null): void
    {
        $paciente = $record->paciente;

        if (! ($arguments['directo'] ?? false)) {
            $efecto?->__invoke();
            $this->abrirWhatsApp($paciente->telefono, $data['mensaje']);

            return;
        }

        $whatsApp = app(WhatsAppService::class);

        try {
            $whatsApp->send($record->medico_id, $paciente->telefono, $data['mensaje'], $record->id);
        } catch (WhatsAppException $e) {
            Notification::make()
                ->danger()
                ->title('No se pudo enviar directo')
                ->body($e->getMessage() . ' Podés usar "Enviar por WhatsApp".')
                ->persistent()
                ->send();

            $action->halt();
        }

        $efecto?->__invoke();

        $uso = $whatsApp->uso($record->medico_id);

        Notification::make()
            ->success()
            ->title('Mensaje enviado por WhatsApp')
            ->body("{$paciente->nombre} {$paciente->apellido}. Quedan {$uso['restantes_hora']} esta hora y {$uso['restantes_dia']} hoy.")
            ->send();
    }

    private function abrirWhatsApp(string $telefono, string $mensaje): void
    {
        $url = "https://api.whatsapp.com/send?phone=549{$telefono}&text=" . rawurlencode($mensaje);

        $this->js('window.open(' . json_encode($url) . ", '_blank')");
    }

    private static function nuevoTurnoToken(): string
    {
        do {
            $token = Str::random(40);
        } while (Turno::withoutGlobalScopes()->where('turno_token', $token)->exists());

        return $token;
    }

    public static function mensajeAvisoAsignacion(Turno $turno): string
    {
        $paciente = $turno->paciente;
        $fecha = Carbon::parse($turno->fecha)->format('d/m/Y');

        return "Hola {$paciente->nombre} {$paciente->apellido}, ¡buenos días!\n\n" .
            'Le confirmamos que su turno con la *' . static::medicoNombreCompleto($turno->medico) . "* quedó asignado correctamente.\n\n" .
            "*{$fecha} a las {$turno->hora} hs*\n" .
            '*' . self::DIRECCION_CONSULTORIO . "*\n" .
            self::INSTRUCCION_TIMBRE . "\n" .
            "Si por algún motivo no puede asistir, le pedimos que nos lo informe con anticipación.\n\n" .
            self::FIRMA_CONSULTORIO;
    }

    public static function mensajeSenia(Turno $turno): string
    {
        $paciente = $turno->paciente;
        $fecha = Carbon::parse($turno->fecha)->format('d/m/Y');
        $monto = auth()->user()->monto_senia;
        $alias = auth()->user()->alias_pago;

        $montoTexto = $monto ? " de *\${$monto}*" : '';
        $aliasTexto = $alias ? "Alias: *{$alias}*\n" : '';
        $costoPractica = $turno->practica?->costo !== null
            ? number_format($turno->practica->costo, 2, ',', '.')
            : '0';

        return "Hola {$paciente->nombre} {$paciente->apellido}, ¡buenos días!\n\n" .
            "Tiene un turno el *{$fecha} a las {$turno->hora} hs*, el valor del mismo es de *\${$costoPractica}*.\n" .
            "Para confirmar su turno deberá abonar una seña{$montoTexto} que luego será descontada del valor total.\n\n" .
            "Información bancaria para abonar la seña:\n" .
            $aliasTexto .
            "CBU: *0140029803505567741050*\n" .
            "Titular de la cuenta: *Mailin Monti*\n\n" .
            "Por favor, envíe el comprobante por este chat dentro de las *48 horas hábiles* para mantener la reserva de su turno.\n\n" .
            self::FIRMA_CONSULTORIO;
    }

    public static function mensajeSeniaPendiente(Turno $turno): string
    {
        $paciente = $turno->paciente;
        $fecha = Carbon::parse($turno->fecha)->format('d/m/Y');

        return "Hola {$paciente->nombre} {$paciente->apellido}, ¡buenos días!\n\n" .
            "Le escribimos por su turno del *{$fecha} a las {$turno->hora} hs*. Todavía no recibimos el comprobante de la seña para confirmar la reserva.\n\n" .
            "Puede enviarlo por este chat. Si necesita nuevamente los datos bancarios, avísenos y se los reenviamos.\n\n" .
            self::FIRMA_CONSULTORIO;
    }

    public static function mensajeCancelacionFaltaPago(Turno $turno): string
    {
        $paciente = $turno->paciente;
        $fecha = Carbon::parse($turno->fecha)->format('d/m/Y');
        $portalUrl = config('app.url') . '/portal-turnos';

        return "Hola {$paciente->nombre} {$paciente->apellido}, ¡buenos días!\n\n" .
            "Le informamos que su turno del *{$fecha} a las {$turno->hora} hs* fue cancelado debido a que no recibimos el pago de la seña dentro del plazo establecido.\n\n" .
            "Si desea reservar un nuevo turno, puede hacerlo desde nuestro portal:\n{$portalUrl}\n\n" .
            "También puede comunicarse con nosotros por este mismo chat para asignarle un nuevo turno.\n\n" .
            self::FIRMA_CONSULTORIO;
    }

    public static function mensajeRecordatorioSemana(Turno $turno): string
    {
        $paciente = $turno->paciente;
        $fecha = Carbon::parse($turno->fecha)->format('d/m/Y');

        return "Hola {$paciente->nombre} {$paciente->apellido}, ¡buenos días!\n\n" .
            'Le recordamos que la próxima semana tiene un turno con la *' . static::medicoNombreCompleto($turno->medico) . "*.\n\n" .
            "*{$fecha} a las {$turno->hora} hs*\n" .
            '*' . self::DIRECCION_CONSULTORIO . "*\n\n" .
            "Unos días antes del turno le enviaremos un mensaje para que confirme su asistencia.\n" .
            "Si por algún motivo no puede asistir, le pedimos que nos lo informe con anticipación por este chat.\n\n" .
            self::FIRMA_CONSULTORIO;
    }

    public static function mensajeRecordatorio(Turno $turno, string $token): string
    {
        $paciente = $turno->paciente;
        $fecha = Carbon::parse($turno->fecha)->format('d/m/Y');
        $appUrl = config('app.url');

        return "Hola {$paciente->nombre} {$paciente->apellido}, ¡buenos días!\n\n" .
            'Le recordamos que tiene un turno con la *' . static::medicoNombreCompleto($turno->medico) . "*.\n\n" .
            "*{$fecha} a las {$turno->hora} hs*\n" .
            '*' . self::DIRECCION_CONSULTORIO . "*\n" .
            self::INSTRUCCION_TIMBRE . "\n\n" .
            "*Confirmar turno:*\n{$appUrl}/turno/confirmar/{$turno->id}?token={$token}\n\n" .
            "*Cancelar turno:*\n{$appUrl}/turno/cancelar/{$turno->id}?token={$token}\n\n" .
            self::FIRMA_CONSULTORIO;
    }

    protected function getHeaderActions(): array
    {
        $whatsApp = app(WhatsAppService::class);
        $medicoId = static::medicoWhatsAppId();

        // El admin no tiene número propio: envía por el del médico de cada turno.
        if (! $whatsApp->isConfigured() || ! $medicoId) {
            return [];
        }

        $conectado = $whatsApp->status($medicoId)['connected'];
        $uso = $whatsApp->uso($medicoId);

        $contador = HeaderAction::make('uso_whatsapp_directo')
            ->label("Esta hora: {$uso['hora']}/{$uso['limite_hora']} · Hoy: {$uso['dia']}/{$uso['limite_dia']}")
            ->icon('heroicon-o-chart-bar')
            ->color(match (true) {
                $uso['restantes_hora'] === 0 || $uso['restantes_dia'] === 0 => 'danger',
                $uso['restantes_hora'] <= 3 || $uso['restantes_dia'] <= 10 => 'warning',
                default => 'gray',
            })
            ->outlined()
            ->tooltip(static::textoUso($uso))
            ->action(fn () => null);

        $riesgo = static::accionRiesgo($whatsApp->salud($medicoId));

        $estado = HeaderAction::make('estado_whatsapp_directo')
            ->label('WhatsApp directo: ' . ($conectado ? 'conectado' : 'desconectado'))
            ->icon($conectado ? 'heroicon-o-signal' : 'heroicon-o-signal-slash')
            ->color($conectado ? 'success' : 'danger')
            ->outlined();

        if ($conectado || ! static::puedeVincularWhatsApp()) {
            return [
                ...array_filter([$riesgo]),
                $contador,
                $estado
                    ->tooltip($conectado ? 'Volver a verificar la conexión' : 'El médico tiene que vincular su número desde esta pantalla')
                    ->action(fn () => $whatsApp->status($medicoId, fresh: true)),
            ];
        }

        return [
            ...array_filter([$riesgo]),
            $contador,
            $estado
                ->tooltip('Vincular tu número de WhatsApp')
                ->modalHeading('Vincular WhatsApp')
                ->modalDescription('Escaneá el QR con el celular del número desde el que querés enviar los mensajes a tus pacientes.')
                ->modalWidth(MaxWidth::Large)
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Cerrar')
                ->mountUsing(fn () => $this->verificarVinculacionWhatsApp())
                ->modalContent(fn () => new HtmlString(
                    '<div wire:poll.5s="verificarVinculacionWhatsApp" class="space-y-3 text-center">' .
                        '<p class="text-sm text-gray-600 dark:text-gray-300">En el celular: <strong>WhatsApp → Dispositivos vinculados → Vincular dispositivo</strong> y escaneá este código.</p>' .
                        ($this->qrVinculacion
                            ? '<img src="' . e($this->qrVinculacion) . '" alt="QR de vinculación" class="mx-auto h-64 w-64 rounded-lg bg-white p-2">'
                            : '<p class="py-16 text-sm text-gray-500 dark:text-gray-400">Generando el QR…</p>') .
                        '<p class="text-xs text-gray-500 dark:text-gray-400">El QR se actualiza solo. Esta ventana se cierra al completar la vinculación.</p>' .
                    '</div>'
                )),
        ];
    }

    private const NIVELES_RIESGO = [
        'low' => ['bajo', 'success', 'heroicon-o-shield-check', 'Funcionamiento normal.'],
        'medium' => ['medio', 'warning', 'heroicon-o-shield-exclamation', 'Límites al 50 % y pausas más largas entre mensajes.'],
        'high' => ['alto', 'danger', 'heroicon-o-shield-exclamation', 'Límites al 20 % y pausas mucho más largas. Conviene pausar los envíos directos.'],
        'critical' => ['crítico', 'danger', 'heroicon-o-no-symbol', 'Envíos directos pausados hasta que baje el riesgo.'],
    ];

    /**
     * Indicador del riesgo de bloqueo del número (monitor de salud del gateway).
     *
     * @param  array{score: int, level: string, signals: array<string, int>, timelockUntil: ?string}|null  $salud
     */
    private static function accionRiesgo(?array $salud): ?HeaderAction
    {
        if (! $salud || ! isset(self::NIVELES_RIESGO[$salud['level']])) {
            return null;
        }

        [$nombre, $color, $icono, $efecto] = self::NIVELES_RIESGO[$salud['level']];

        $hasta = $salud['timelockUntil']
            ? Carbon::parse($salud['timelockUntil'])->setTimezone(config('services.whatsapp.zona_horaria'))
            : null;

        $detalle = collect($salud['signals'] ?? [])
            ->map(fn ($cantidad, $senial) => "{$senial}: {$cantidad}")
            ->implode(' · ');

        $tooltip = "Riesgo de bloqueo {$salud['score']}/100. {$efecto}"
            . ($detalle ? " Últimas 24 h: {$detalle}." : '')
            . ($hasta ? " WhatsApp bloqueó los mensajes a contactos nuevos hasta el {$hasta->format('d/m H:i')}." : '');

        return HeaderAction::make('riesgo_whatsapp_directo')
            ->label("Riesgo: {$nombre}" . ($hasta ? ' · contactos nuevos bloqueados' : ''))
            ->icon($icono)
            ->color($hasta && $salud['level'] === 'low' ? 'warning' : $color)
            ->outlined()
            ->tooltip($tooltip)
            ->action(fn () => null);
    }

    /**
     * Médico cuyo número usa el usuario actual: el propio para médicos, el de su médico
     * para secretarios. El admin no tiene (null).
     */
    public static function medicoWhatsAppId(): ?int
    {
        return role(Roles::Admin) ? null : user()?->medico_id;
    }

    /**
     * Cada médico vincula su propio número; los secretarios lo usan pero no lo cambian.
     */
    public static function puedeVincularWhatsApp(): bool
    {
        return role(Roles::Medico) && static::medicoWhatsAppId() !== null;
    }

    /**
     * Polling del modal de vinculación: actualiza el QR y cierra el modal cuando el número quedó conectado.
     */
    public function verificarVinculacionWhatsApp(): void
    {
        if (! static::puedeVincularWhatsApp()) {
            return;
        }

        try {
            ['connected' => $conectado, 'qr' => $this->qrVinculacion] = app(WhatsAppService::class)->qr(static::medicoWhatsAppId());
        } catch (WhatsAppException) {
            $this->qrVinculacion = null;

            return;
        }

        if (! $conectado) {
            return;
        }

        $this->qrVinculacion = null;
        $this->unmountAction();

        Notification::make()
            ->success()
            ->title('WhatsApp vinculado')
            ->body('Ya podés usar "Enviar directo".')
            ->send();
    }

    public function getTitle(): string
    {
        return 'Recordatorios de turnos';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(Turno::query())
            ->defaultSort('fecha', 'asc')
            ->columns([
                TextColumn::make('paciente.apellido')
                    ->label('Paciente')
                    ->formatStateUsing(fn ($record) => $record->paciente
                        ? $record->paciente->apellido . ', ' . $record->paciente->nombre
                        : '—'
                    )
                    ->searchable(query: fn ($query, $search) => $query->whereHas('paciente', fn ($q) => $q
                        ->where('apellido', 'like', "%{$search}%")
                        ->orWhere('nombre', 'like', "%{$search}%")
                    ))
                    ->sortable(),

                TextColumn::make('fecha')
                    ->label('Fecha')
                    ->date('d/m/Y')
                    ->sortable(),

                TextColumn::make('hora')
                    ->label('Hora')
                    ->visibleFrom('sm'),

                TextColumn::make('practica.nombre')
                    ->label('Práctica')
                    ->default('-')
                    ->visibleFrom('sm'),

                TextColumn::make('estado')
                    ->label('Estado')
                    ->badge()
                    ->visibleFrom('sm'),

                TextColumn::make('aviso_asignacion_enviado_at')
                    ->label('Aviso enviado')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->visible(fn () => $this->activeTab === 'aviso_asignacion')
                    ->visibleFrom('sm'),

                TextColumn::make('senia_informada_at')
                    ->label('Seña informada')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->visible(fn () => $this->activeTab === 'informados')
                    ->visibleFrom('sm'),

                TextColumn::make('paciente.telefono')
                    ->label('Teléfono')
                    ->placeholder('Sin teléfono')
                    ->visibleFrom('sm'),
            ])
            ->actions([
                // Tab 0: enviar aviso de turno asignado
                static::accionWhatsApp('enviar_aviso_asignacion')
                    ->tooltip('Enviar aviso de turno asignado')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (Turno $record) => ($this->activeTab === 'aviso_asignacion' || $this->activeTab === null) && $record->paciente_id !== null)
                    ->modalHeading('Enviar aviso de turno asignado')
                    ->modalDescription('Al enviar, el aviso se marcará como enviado.')
                    ->fillForm(fn (Turno $record) => ['mensaje' => static::mensajeAvisoAsignacion($record)])
                    ->action(fn (TableAction $action, Turno $record, array $data, array $arguments) => $this->enviarWhatsApp(
                        $action, $record, $data, $arguments,
                        fn () => $record->update(['aviso_asignacion_enviado_at' => now()]),
                    )),

                // Tab 1: informar seña
                static::accionWhatsApp('informar_senia')
                    ->tooltip('Informar seña')
                    ->icon('heroicon-o-chat-bubble-left-ellipsis')
                    ->color('success')
                    ->visible(fn (Turno $record) => $this->activeTab === 'sin_informar' && $record->paciente_id !== null)
                    ->modalHeading('Informar seña')
                    ->modalDescription('Al enviar, la seña se marcará como informada.')
                    ->fillForm(fn (Turno $record) => ['mensaje' => static::mensajeSenia($record)])
                    ->action(fn (TableAction $action, Turno $record, array $data, array $arguments) => $this->enviarWhatsApp(
                        $action, $record, $data, $arguments,
                        fn () => $record->update(['senia_informada_at' => now()]),
                    )),

                // Tab 2: escribir por WhatsApp (precargado con recordatorio de seña pendiente; no marca nada)
                static::accionWhatsApp('ver_whatsapp_senia')
                    ->label('Ir a WhatsApp')
                    ->tooltip('Ir a WhatsApp')
                    ->icon('heroicon-o-chat-bubble-left-ellipsis')
                    ->color('success')
                    ->visible(fn (Turno $record) => $this->activeTab === 'informados' && $record->paciente_id !== null)
                    ->modalHeading('Escribir por WhatsApp')
                    ->modalDescription('Mensaje sugerido para recordar la seña pendiente. Enviarlo no cambia el estado del turno.')
                    ->fillForm(fn (Turno $record) => ['mensaje' => static::mensajeSeniaPendiente($record)])
                    ->action(fn (TableAction $action, Turno $record, array $data, array $arguments) => $this->enviarWhatsApp(
                        $action, $record, $data, $arguments,
                    )),

                // Tab 2: marcar seña como pagada
                TableAction::make('marcar_pagada')
                    ->tooltip('Marcar como pagada')
                    ->icon('heroicon-o-check-circle')
                    ->iconButton()
                    ->color('primary')
                    ->visible(fn (Turno $record) => $this->activeTab === 'informados' && $record->paciente_id !== null)
                    ->requiresConfirmation()
                    ->modalIcon('heroicon-o-check-circle')
                    ->modalIconColor('success')
                    ->modalHeading('Confirmar pago de seña')
                    ->modalDescription(fn (Turno $record) => "¿Confirmar que {$record->paciente->nombre} {$record->paciente->apellido} abonó la seña?")
                    ->action(function (Turno $record) {
                        $record->update([
                            'senia_informada_at' => $record->senia_informada_at ?? now(),
                            'senia_pagada_at' => now(),
                        ]);

                        Notification::make()
                            ->success()
                            ->title('Seña registrada como pagada')
                            ->send();
                    }),

                // Tab 2: cancelar por falta de pago
                static::accionWhatsApp('cancelar_falta_pago')
                    ->tooltip('Cancelar por falta de pago de seña')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (Turno $record) => $this->activeTab === 'informados'
                        && $record->paciente_id !== null
                        && $record->senia_informada_at
                        && $record->senia_informada_at->diffInDays(now()) >= 2
                    )
                    ->modalHeading('Cancelar turno por falta de pago de seña')
                    ->modalDescription('Al enviar, el turno se cancelará.')
                    ->modalSubmitActionLabel('Cancelar turno y enviar')
                    ->fillForm(fn (Turno $record) => ['mensaje' => static::mensajeCancelacionFaltaPago($record)])
                    ->action(fn (TableAction $action, Turno $record, array $data, array $arguments) => $this->enviarWhatsApp(
                        $action, $record, $data, $arguments,
                        function () use ($record) {
                            $record->update(['estado' => EstadosTurno::Cancelado]);

                            Notification::make()
                                ->warning()
                                ->title('Turno cancelado')
                                ->body("{$record->paciente->nombre} {$record->paciente->apellido}")
                                ->send();
                        },
                    )),

                // Tab 3: recordatorio informativo una semana antes (sin links)
                static::accionWhatsApp('enviar_recordatorio_semana')
                    ->tooltip('Enviar recordatorio de una semana')
                    ->icon('heroicon-o-calendar')
                    ->color('warning')
                    ->visible(fn (Turno $record) => $this->activeTab === 'recordatorio_semana' && $record->paciente_id !== null)
                    ->modalHeading('Enviar recordatorio de una semana')
                    ->modalDescription('Al enviar, el recordatorio de una semana se marcará como enviado.')
                    ->fillForm(fn (Turno $record) => ['mensaje' => static::mensajeRecordatorioSemana($record)])
                    ->action(fn (TableAction $action, Turno $record, array $data, array $arguments) => $this->enviarWhatsApp(
                        $action, $record, $data, $arguments,
                        fn () => $record->update(['recordatorio_semana_enviado_at' => now()]),
                    )),

                // Tab 4: enviar recordatorio con links de confirmación/cancelación.
                // El token se genera al abrir el modal (para mostrar los links en el preview)
                // y recién se guarda al enviar.
                static::accionWhatsApp('enviar_recordatorio')
                    ->tooltip('Enviar recordatorio')
                    ->icon('heroicon-o-bell-alert')
                    ->color('warning')
                    ->visible(fn (Turno $record) => $this->activeTab === 'recordatorio' && $record->paciente_id !== null)
                    ->modalHeading('Enviar recordatorio de turno')
                    ->modalDescription('Al enviar, el recordatorio se marcará como enviado. No borres los links de confirmar y cancelar.')
                    ->fillForm(function (Turno $record) {
                        $token = static::nuevoTurnoToken();

                        return [
                            'token' => $token,
                            'mensaje' => static::mensajeRecordatorio($record, $token),
                        ];
                    })
                    ->action(fn (TableAction $action, Turno $record, array $data, array $arguments) => $this->enviarWhatsApp(
                        $action, $record, $data, $arguments,
                        fn () => $record->update([
                            'recordatorio_enviado_at' => now(),
                            'turno_token' => $data['token'],
                        ]),
                    )),

                // Todos los tabs: editar turno
                EditAction::make()
                    ->tooltip('Editar turno')
                    ->slideOver(),

                // Todos los tabs: editar paciente (cuando tiene uno asignado)
                TableAction::make('edit_paciente')
                    ->tooltip('Editar paciente')
                    ->icon('heroicon-o-user')
                    ->iconButton()
                    ->color('gray')
                    ->visible(fn (Turno $record) => $record->paciente_id !== null)
                    ->slideOver()
                    ->form(PacienteResource::getForm())
                    ->fillForm(fn (Turno $record) => $record->paciente->attributesToArray())
                    ->action(function (Turno $record, array $data) {
                        $record->paciente->update($data);

                        Notification::make()
                            ->success()
                            ->title('Paciente actualizado')
                            ->send();
                    }),
            ])
            ->paginated([10, 25, 50]);
    }

    public function getTabs(): array
    {
        $estadosActivos = [EstadosTurno::Pendiente->value];
        $businessDates = static::nextBusinessDays(2);

        return [
            'sin_informar' => Tab::make('Sin informar seña')
                ->icon('heroicon-o-bell-slash')
                ->badge(
                    Turno::query()
                        ->whereNull('senia_informada_at')
                        ->whereNull('senia_pagada_at')
                        ->whereIn('estado', $estadosActivos)
                        ->whereDate('fecha', '>=', today())
                        ->count()
                )
                ->modifyQueryUsing(fn ($query) => $query
                    ->whereNull('senia_informada_at')
                    ->whereNull('senia_pagada_at')
                    ->whereIn('estado', $estadosActivos)
                    ->whereDate('fecha', '>=', today())
                ),

            'informados' => Tab::make('Seña informada, sin pagar')
                ->icon('heroicon-o-clock')
                ->badge(
                    Turno::query()
                        ->whereNotNull('senia_informada_at')
                        ->whereNull('senia_pagada_at')
                        ->whereIn('estado', $estadosActivos)
                        ->whereDate('fecha', '>=', today())
                        ->count()
                )
                ->modifyQueryUsing(fn ($query) => $query
                    ->whereNotNull('senia_informada_at')
                    ->whereNull('senia_pagada_at')
                    ->whereIn('estado', $estadosActivos)
                    ->whereDate('fecha', '>=', today())
                ),

            'aviso_asignacion' => Tab::make('Turno asignado')
                ->icon('heroicon-o-calendar-days')
                ->badge(
                    Turno::query()
                        ->whereNull('aviso_asignacion_enviado_at')
                        ->whereNotNull('senia_pagada_at')
                        ->whereIn('estado', $estadosActivos)
                        ->whereDate('fecha', '>=', today())
                        ->count()
                )
                ->modifyQueryUsing(fn ($query) => $query
                    ->whereNull('aviso_asignacion_enviado_at')
                    ->whereNotNull('senia_pagada_at')
                    ->whereIn('estado', $estadosActivos)
                    ->whereDate('fecha', '>=', today())
                ),

            'recordatorio_semana' => Tab::make('Recordatorio 1 semana')
                ->icon('heroicon-o-calendar')
                ->badge(static::queryRecordatorioSemana(Turno::query())->count())
                ->modifyQueryUsing(fn ($query) => static::queryRecordatorioSemana($query)),

            'recordatorio' => Tab::make('Recordatorio pendiente')
                ->icon('heroicon-o-bell-alert')
                ->badge(
                    Turno::query()
                        ->whereNull('recordatorio_enviado_at')
                        ->whereIn('estado', $estadosActivos)
                        ->where(function ($q) use ($businessDates) {
                            foreach ($businessDates as $date) {
                                $q->orWhereDate('fecha', $date);
                            }
                        })
                        ->count()
                )
                ->modifyQueryUsing(fn ($query) => $query
                    ->whereNull('recordatorio_enviado_at')
                    ->whereIn('estado', $estadosActivos)
                    ->where(function ($q) use ($businessDates) {
                        foreach ($businessDates as $date) {
                            $q->orWhereDate('fecha', $date);
                        }
                    })
                ),
        ];
    }

    /**
     * Turnos que entran en la ventana de la próxima semana (hasta 7 días corridos),
     * excluyendo los que ya caen en la ventana del recordatorio de 2 días hábiles:
     * esos reciben directamente el recordatorio con links de confirmación.
     */
    public static function queryRecordatorioSemana(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        $ultimoDiaVentana48hs = last(static::nextBusinessDays(2));

        return $query
            ->whereNull('recordatorio_semana_enviado_at')
            ->whereNull('recordatorio_enviado_at')
            ->whereIn('estado', [EstadosTurno::Pendiente->value])
            ->whereDate('fecha', '>', $ultimoDiaVentana48hs)
            ->whereDate('fecha', '<=', today()->addDays(7));
    }

    public static function nextBusinessDays(int $count): array
    {
        $dates = [];
        $current = Carbon::today();
        while (count($dates) < $count) {
            $current = $current->copy()->addDay();
            if (static::isDiaHabil($current)) {
                $dates[] = $current->format('Y-m-d');
            }
        }
        return $dates;
    }

    public static function businessDaysSince(Carbon $from): int
    {
        $count = 0;
        $current = $from->copy()->startOfDay()->addDay();
        $today = Carbon::today();
        while ($current->lte($today)) {
            if (static::isDiaHabil($current)) {
                $count++;
            }
            $current->addDay();
        }
        return $count;
    }

    private static function isDiaHabil(Carbon $date): bool
    {
        return ! $date->isSunday();
    }
}
