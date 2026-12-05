<?php

namespace App\Filament\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PerfilPortalPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = null;

    protected static bool $shouldRegisterNavigation = false;

    protected static string $view = 'filament.pages.perfil-portal';

    protected static ?string $slug = 'configuracion';

    public function getTitle(): string
    {
        return 'Configuración';
    }

    public ?array $data = [];

    public function mount(): void
    {
        $user = auth()->user();

        $this->form->fill([
            'especialidad' => $user->especialidad,
            'descripcion' => $user->descripcion,
            'foto_portal' => $user->foto_portal,
            'whatsapp' => $user->whatsapp,
            'portal_turnos_activo' => (bool) $user->portal_turnos_activo,
            'monto_senia' => $user->monto_senia,
            'alias_pago' => $user->alias_pago,
            'cbu' => $user->cbu,
            'titular_cuenta' => $user->titular_cuenta,
            'nombre_consultorio' => $user->nombre_consultorio,
            'titulo_profesional' => $user->titulo_profesional,
            'direccion_consultorio' => $user->direccion_consultorio,
            'indicaciones_llegada' => $user->indicaciones_llegada,
            'resumen_diario_turnos' => (bool) $user->resumen_diario_turnos,
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Configuración de notificaciones')
                    ->description('Datos de pago que se informan al paciente para confirmar el turno.')
                    ->schema([
                        TextInput::make('monto_senia')
                            ->label('Monto de seña')
                            ->numeric()
                            ->prefix('$')
                            ->minValue(0)
                            ->helperText('Monto que se informa al paciente como seña para confirmar el turno.'),

                        TextInput::make('alias_pago')
                            ->label('Alias de pago')
                            ->placeholder('Ej: consultorio.perez.mp')
                            ->helperText('Alias al que el paciente debe enviar la seña (Mercado Pago, transferencia, etc.).')
                            ->maxLength(100),

                        TextInput::make('cbu')
                            ->label('CBU / CVU')
                            ->placeholder('22 dígitos')
                            ->regex('/^\d{22}$/')
                            ->validationMessages(['regex' => 'El CBU/CVU tiene que tener 22 dígitos, sin espacios.'])
                            ->maxLength(22),

                        TextInput::make('titular_cuenta')
                            ->label('Titular de la cuenta')
                            ->placeholder('Ej: Ana López')
                            ->maxLength(120),

                        Toggle::make('resumen_diario_turnos')
                            ->label('Recibir resumen diario de turnos por mail')
                            ->helperText('Todos los días a las 22:00 se envía a tu correo el listado de turnos del día siguiente.'),
                    ]),

                Section::make('Datos del consultorio')
                    ->description('Se usan en los mensajes de WhatsApp a los pacientes. Lo que dejes vacío no se incluye.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('nombre_consultorio')
                            ->label('Nombre del consultorio')
                            ->placeholder('Ej: Consultorio López')
                            ->helperText('Firma de los mensajes. Si queda vacío, se firma con tu nombre.')
                            ->maxLength(120),

                        Select::make('titulo_profesional')
                            ->label('Título')
                            ->options(User::TITULOS_PROFESIONALES)
                            ->placeholder('Sin título')
                            ->helperText('Ej: "su turno con la Dra. Ana López".'),

                        TextInput::make('direccion_consultorio')
                            ->label('Dirección')
                            ->placeholder('Ej: Av. Siempre Viva 742, 2° B, Springfield.')
                            ->maxLength(200)
                            ->columnSpanFull(),

                        Textarea::make('indicaciones_llegada')
                            ->label('Indicaciones para llegar')
                            ->placeholder('Ej: Al llegar, toque el timbre para que puedan bajar a abrirle.')
                            ->rows(2)
                            ->maxLength(300)
                            ->columnSpanFull(),
                    ]),

                Section::make('Configuración del portal')
                    ->description('Controlá cómo los pacientes pueden encontrarte y reservar turnos desde el portal web.')
                    ->schema([
                        Toggle::make('portal_turnos_activo')
                            ->label('Activar portal de turnos')
                            ->helperText('Cuando está activo, los pacientes pueden encontrarte en el portal y reservar turnos.'),

                        TextInput::make('especialidad')
                            ->label('Especialidad')
                            ->placeholder('Ej: Cardiología, Pediatría…')
                            ->maxLength(120),

                        TextInput::make('whatsapp')
                            ->label('WhatsApp de contacto')
                            ->placeholder('Ej: 5491112345678')
                            ->helperText('Número completo con código de país, sin +, sin espacios.')
                            ->maxLength(30),

                        Textarea::make('descripcion')
                            ->label('Descripción')
                            ->placeholder('Una breve presentación que verán los pacientes…')
                            ->rows(4)
                            ->maxLength(500),

                        FileUpload::make('foto_portal')
                            ->label('Foto de perfil')
                            ->image()
                            ->imageEditor()
                            ->directory(fn () => 'usuarios/'.auth()->id().'/configuracion')
                            ->maxSize(2048)
                            ->helperText('Imagen cuadrada recomendada. Máximo 2 MB.'),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();

        $user = auth()->user();

        $user->fill([
            'especialidad' => $state['especialidad'],
            'descripcion' => $state['descripcion'],
            'foto_portal' => $state['foto_portal'],
            'whatsapp' => $state['whatsapp'],
            'monto_senia' => $state['monto_senia'] ?: null,
            'alias_pago' => $state['alias_pago'] ?: null,
            'cbu' => $state['cbu'] ?: null,
            'titular_cuenta' => $state['titular_cuenta'] ?: null,
            'nombre_consultorio' => $state['nombre_consultorio'] ?: null,
            'titulo_profesional' => $state['titulo_profesional'] ?: null,
            'direccion_consultorio' => $state['direccion_consultorio'] ?: null,
            'indicaciones_llegada' => $state['indicaciones_llegada'] ?: null,
            'resumen_diario_turnos' => (bool) $state['resumen_diario_turnos'],
        ]);
        $user->save();

        // portal_turnos_activo is not in $fillable — update via query builder
        DB::table('users')
            ->where('id', $user->id)
            ->update(['portal_turnos_activo' => $state['portal_turnos_activo'] ? 1 : 0]);

        Notification::make()
            ->success()
            ->title('Perfil actualizado')
            ->send();
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label('Guardar cambios')
                ->submit('save'),
        ];
    }
}
