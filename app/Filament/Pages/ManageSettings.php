<?php

namespace App\Filament\Pages;

use App\Enums\NotificationChannel;
use App\Services\SettingsService;
use App\Support\Audit;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/** System settings (Superadmin only). Every change is written through SettingsService and recorded in the audit log with a reason. */
class ManageSettings extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Settings';

    protected static ?string $title = 'System settings';

    protected static ?string $slug = 'settings';

    public const INT_KEYS = ['otp_ttl_minutes', 'otp_max_attempts', 'otp_resend_cooldown_seconds', 'otp_max_sends_per_hour', 'approval_expiry_days', 'reservation_hours', 'renewal_window_days', 'max_duration_months'];

    public const LIST_KEYS = ['payment_reminder_days', 'expiry_reminder_days'];

    public const KEYS = ['currency', 'otp_ttl_minutes', 'otp_max_attempts', 'otp_resend_cooldown_seconds', 'otp_max_sends_per_hour', 'approval_expiry_days', 'reservation_hours',
        'payment_reminder_days', 'expiry_reminder_days', 'renewal_window_days', 'max_duration_months', 'default_notification_channel'];

    public ?array $data = [];

    public static function canAccess(): bool
    {
        $u = auth()->user();

        return (bool) $u && $u->isSuperadmin();
    }

    public function mount(): void
    {
        $this->form->fill($this->current());
    }

    /** @return array<string, mixed> */
    private function current(): array
    {
        $s = app(SettingsService::class);
        $s->forget();

        return collect(self::KEYS)->mapWithKeys(fn ($k) => [$k => $s->get($k)])->all();
    }

    private static function listRule(string $label, int $max)
    {
        return fn () => function (string $a, $v, \Closure $fail) use ($label, $max) {
            $items = array_filter(array_map('trim', explode(',', (string) $v)), fn ($x) => $x !== '');
            if (! $items) return $fail("$label: enter at least one number of days.");
            if (count($items) > 8) return $fail("$label: at most 8 values.");
            foreach ($items as $i) {
                if (! ctype_digit($i) || (int) $i < 1 || (int) $i > $max) return $fail("$label: every value must be a whole number of days between 1 and $max.");
            }
        };
    }

    public function form(Schema $schema): Schema
    {
        $num = fn (string $name, string $label, int $min, int $max, string $help) => TextInput::make($name)->label($label)->numeric()->integer()->required()->minValue($min)->maxValue($max)->helperText($help);

        return $schema->statePath('data')->components([
            Section::make('General')->columns(['default' => 1, 'md' => 2])->schema([
                TextInput::make('currency')->label('Currency code')->required()->length(3)->alpha()->dehydrateStateUsing(fn ($state) => strtoupper((string) $state))
                    ->helperText('ISO code shown on amounts, e.g. AED. Existing records keep the currency they were created with.'),
                Select::make('default_notification_channel')->label('Default notification channel')->options(NotificationChannel::options())->required()->native(false),
            ]),
            Section::make('One-time codes (OTP)')->columns(['default' => 1, 'md' => 2])->schema([
                $num('otp_ttl_minutes', 'Code validity (minutes)', 1, 60, 'How long a code works.'),
                $num('otp_max_attempts', 'Maximum wrong attempts', 1, 10, 'Attempts before the code is locked.'),
                $num('otp_resend_cooldown_seconds', 'Resend cool-down (seconds)', 0, 600, '0 = no wait. Otherwise the minimum wait before requesting another code.'),
                $num('otp_max_sends_per_hour', 'Maximum codes per hour', 1, 20, 'Per sign-in identifier.'),
            ]),
            Section::make('Workflows & reminders')->columns(['default' => 1, 'md' => 2])->schema([
                $num('approval_expiry_days', 'Approval expiry (days)', 1, 30, 'How long an approval request stays open.'),
                $num('reservation_hours', 'Unit reservation (hours)', 1, 720, 'How long a unit is held for an open rental application.'),
                $num('renewal_window_days', 'Renewal window (days before expiry)', 1, 365, 'Tenants can request a renewal this many days before the end date.'),
                $num('max_duration_months', 'Maximum rental duration (months)', 1, 36, 'Upper limit for new agreements (hard limit 36).'),
                TextInput::make('payment_reminder_days')->label('Payment reminders (days before due)')->required()->placeholder('7,3,1')->rules([self::listRule('Payment reminders', 90)])
                    ->helperText('Comma-separated, e.g. 7,3,1.'),
                TextInput::make('expiry_reminder_days')->label('Expiry reminders (days before end)')->required()->placeholder('30,15,7,1')->rules([self::listRule('Expiry reminders', 365)])
                    ->helperText('Comma-separated, e.g. 30,15,7,1.'),
            ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->footer([Actions::make([$this->saveAction()])]),
        ]);
    }

    public function saveAction(): Action
    {
        return Action::make('save')->label('Save settings')->icon('heroicon-o-check')
            ->requiresConfirmation()->modalHeading('Save system settings?')->modalDescription('These settings affect every user immediately. The change is recorded in the audit log.')
            ->schema([Textarea::make('reason')->label('Reason for the change')->required()->minLength(5)->maxLength(1000)->rows(3)])
            ->action(fn (array $data) => $this->save($data['reason']));
    }

    public function save(string $reason): void
    {
        abort_unless(static::canAccess(), 403);
        $state = $this->form->getState();
        $settings = app(SettingsService::class);
        $old = $new = [];
        foreach (self::KEYS as $key) {
            $value = $state[$key] ?? null;
            if (in_array($key, self::INT_KEYS, true)) $value = (int) $value;
            if (in_array($key, self::LIST_KEYS, true)) $value = implode(',', array_unique(array_map('intval', array_filter(array_map('trim', explode(',', (string) $value)), 'strlen'))));
            $before = $settings->get($key);
            if (in_array($key, self::INT_KEYS, true)) $before = (int) $before;
            if ((string) $before !== (string) $value) {
                $old[$key] = $before;
                $new[$key] = $value;
            }
        }
        if (! $new) {
            Notification::make()->info()->title('Nothing changed')->send();

            return;
        }
        foreach ($new as $k => $v) $settings->set($k, $v);
        Audit::log('settings.updated', null, $old, $new, trim($reason));
        Notification::make()->success()->title('Settings saved')->send();
    }
}
