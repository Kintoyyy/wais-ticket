<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Models\User;
use App\Notifications\StaffAlert;
use App\Services\Mail\InboxException;
use App\Services\Mail\ResendInbox;
use DirectoryTree\ImapEngine\Laravel\Facades\Imap;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Notification as Notifications;
use Throwable;

class EmailSettings extends SettingsPage
{
    protected static ?string $title = 'Email';

    protected static ?string $slug = 'email';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-envelope';

    protected static ?int $navigationSort = 2;

    private const SMTP = 'mail.mailers.smtp';

    private const IMAP = 'imap.mailboxes.default';

    protected function fields(): array
    {
        $sends = fn (Get $get): bool => self::isReal($get('mail.default'));
        $smtp = fn (Get $get): bool => $get('mail.default') === 'smtp';
        $resend = fn (Get $get): bool => $get('mail.default') === 'resend';
        $reads = fn (Get $get): bool => filled($get(self::IMAP.'.host'));

        return [
            Section::make('Sending')->description('For invites, ticket updates and alerts.')->columns(2)->schema([
                Select::make('mail.default')->label('Send emails with')->options(fn () => array_replace(['log' => 'Nothing (off)', 'resend' => 'Resend', 'smtp' => 'Another mail server'], self::isReal($now = config('mail.default')) && ! in_array($now, ['resend', 'smtp'], true) ? [$now => ucfirst($now)] : []))
                    ->required()->selectablePlaceholder(false)->live()->columnSpanFull()
                    ->dehydrateStateUsing(fn (string $state) => $state === 'log' && ! self::isReal(config('mail.default')) ? config('mail.default') : $state),
                $this->secret('mail.mailers.resend.password', 'Resend API key')->columnSpanFull()->visible($resend)
                    ->required(fn () => blank(config('mail.mailers.resend.password')))->helperText('Get one at resend.com/api-keys. It needs full access so the Inbox page works.'),
                $this->server(self::SMTP, 'Mail server')->required($smtp)->visible($smtp)->helperText('With Gmail, use smtp.gmail.com, port 587 and an app password.'),
                $this->port(self::SMTP)->required($smtp)->visible($smtp),
                TextInput::make(self::SMTP.'.username')->label('Username')->maxLength(255)->autocomplete('off')->visible($smtp),
                $this->password(self::SMTP)->visible($smtp),
                TextInput::make('mail.from.address')->label('Send from')->email()->maxLength(255)->required($sends)->visible($sends)
                    ->helperText(fn (Get $get) => $resend($get) ? 'Use a domain you have verified in Resend.' : null),
                TextInput::make('mail.from.name')->label('Sender name')->maxLength(60)->visible($sends),
            ]),
            Section::make('Receiving')->description('Emails to your support address become tickets, and replies are added to theirs.')->schema([
                TextInput::make('support.email')->label('Support address')->email()->maxLength(255)->helperText('Where companies write to you. Replies to ticket emails go here.'),
                TextInput::make('services.resend.inbox')->label('Resend inbox ID')->uuid()->visible($resend)
                    ->helperText('Your staff read and answer this inbox on the Inbox page. Leave blank to turn it off.'),
            ]),
            Section::make('Receiving from a mailbox')->description('Only if your support address is a normal mailbox. With Gmail, use imap.gmail.com, port 993 and an app password.')->columns(2)->collapsed(fn () => blank(config(self::IMAP.'.host')))->schema([
                $this->server(self::IMAP, 'Mailbox server')->live(onBlur: true)->helperText('Leave blank to turn this off.'),
                $this->port(self::IMAP)->required($reads),
                TextInput::make(self::IMAP.'.username')->label('Username')->maxLength(255)->autocomplete('off')->required($reads),
                $this->password(self::IMAP),
            ]),
            Section::make('Who gets emailed')->schema([
                Toggle::make('support.email_companies')->label('Email companies when a ticket is opened, answered, fixed or closed')->helperText('When this is off, they still see it in the portal.'),
                Toggle::make('support.ticket_emails')->label('Email our team about new and assigned tickets')->helperText('Routine monitoring alerts stay in the bell and Telegram; only total outages (S1) and direct assignments are emailed.'),
                Toggle::make('support.urgent_emails')->label('Email our team about urgent problems')->helperText('Early warnings and repeat nudges stay in the bell and Telegram; only actual late tickets and system failures are emailed.'),
            ]),
        ];
    }

    protected function tests(): array
    {
        return [
            Action::make('testSending')->label('Save and send me a test')->color('gray')->action(function (): void {
                $this->store();
                self::sendTest(auth()->user());
            }),
            Action::make('testReceiving')->label('Save and test the inbox')->color('gray')->action(function (): void {
                $this->store();
                $this->tryMailbox();
            }),
        ];
    }

    protected function current(string $key): mixed
    {
        return $key === 'mail.default' && ! self::isReal(config($key)) ? 'log' : parent::current($key);
    }

    public static function isReal(?string $mailer): bool
    {
        return ! in_array($mailer, ['log', 'array'], true);
    }

    public static function sendTest(User $to): void
    {
        try {
            // Someone is waiting.
            config([self::SMTP.'.timeout' => 15, 'mail.mailers.resend.timeout' => 15]);
            Notifications::sendNow($to, new StaffAlert('Test from '.config('app.name'), 'If you can read this, email sending works.', url('/admin')), ['mail']);
            $real = self::isReal(config('mail.default'));
            Notification::make()->title($real ? "Sent to {$to->email}" : 'Email is off, so it only went to the log file')->color($real ? 'success' : 'warning')->send();
        } catch (Throwable $e) {
            report($e);
            Notification::make()->danger()->title('The email could not be sent')->body(e(str($e->getMessage())->limit(300)))->persistent()->send();
        }
    }

    private function tryMailbox(): void
    {
        if (ResendInbox::isOn()) {
            try {
                Notification::make()->success()->title('Connected to '.(app(ResendInbox::class)->details()['email_address'] ?? 'the inbox'))->send();
            } catch (InboxException $e) {
                Notification::make()->danger()->title('The inbox could not be opened')->body(e($e->getMessage()))->persistent()->send();
            }
        }

        if (ResendInbox::isOn() && blank(config(self::IMAP.'.host'))) {
            return;
        }

        if (blank(config(self::IMAP.'.host'))) {
            Notification::make()->warning()->title('Fill in the mailbox first')->send();

            return;
        }

        try {
            $mailbox = Imap::build([...config(self::IMAP), 'timeout' => 15]);
            $mailbox->inbox();
            $mailbox->disconnect();
            Notification::make()->success()->title('Connected to the mailbox')->send();
        } catch (Throwable $e) {
            report($e);
            Notification::make()->danger()->title('The mailbox could not be opened')->body(e(str($e->getMessage())->limit(300)))->persistent()->send();
        }
    }

    private function server(string $group, string $label): TextInput
    {
        return TextInput::make("{$group}.host")->label($label)->maxLength(255)->regex('/^[a-z0-9.-]+$/i')->validationMessages(['regex' => 'Enter only the name, such as mail.example.com.']);
    }

    private function port(string $group): TextInput
    {
        return TextInput::make("{$group}.port")->label('Port')->integer()->minValue(1)->maxValue(65535);
    }

    /** Otherwise a changed server would be sent the password saved for the old one. */
    private function password(string $group): TextInput
    {
        return $this->secret("{$group}.password", 'Password')
            ->required(fn (Get $get) => filled(config("{$group}.password")) && filled($get("{$group}.host")) && $get("{$group}.host") !== config("{$group}.host"))
            ->validationMessages(['required' => 'Enter the password again because the server changed.']);
    }
}
