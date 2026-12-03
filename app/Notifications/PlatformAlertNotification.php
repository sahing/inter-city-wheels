<?php

namespace App\Notifications;

use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PlatformAlertNotification extends Notification
{
    /**
     * @param  array<string, mixed>  $meta
     * @param  list<string>  $lines
     */
    public function __construct(
        public readonly string $event,
        public readonly string $title,
        public readonly string $message,
        public readonly string $category = 'booking',
        public readonly array $meta = [],
        public readonly array $lines = [],
        public readonly ?string $actionLabel = null,
        public readonly ?string $actionUrl = null,
        public readonly bool $sendEmail = true,
        public readonly bool $bypassEventToggle = false,
        public readonly bool $useRawContent = false,
    ) {}

    /**
     * Deliver in-app database notification always (except email-only verification link),
     * and deliver email ONLY when:
     *   1) $this->sendEmail is true AND Admin settings enable this event (or manual resend bypasses toggle), AND
     *   2) the recipient email address is verified (anti-spam gate).
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $isVerificationMail = $this->event === 'auth.email_verification';
        $eventEmailAllowed = $this->sendEmail && ($this->bypassEventToggle || PlatformSetting::isEmailEventEnabled($this->event));

        if ($notifiable instanceof AnonymousNotifiable) {
            if (! $eventEmailAllowed) {
                return [];
            }

            $routeMail = strtolower(trim((string) ($notifiable->routes['mail'] ?? '')));
            if ($routeMail === '' || ! filter_var($routeMail, FILTER_VALIDATE_EMAIL)) {
                return [];
            }

            if ($isVerificationMail) {
                return ['mail'];
            }

            $verifiedExists = User::whereRaw('LOWER(email) = ?', [$routeMail])
                ->whereNotNull('email_verified_at')
                ->exists();

            return $verifiedExists ? ['mail'] : [];
        }

        $channels = $isVerificationMail ? [] : ['database'];

        if ($eventEmailAllowed && $this->notifiableHasVerifiedEmail($notifiable)) {
            $userRole = (string) ($notifiable->role ?? 'customer');
            if ($isVerificationMail || PlatformSetting::isRoleTargetEnabledForEvent($this->event, $userRole)) {
                $channels[] = 'mail';
            }
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $recipientName = ! empty($notifiable->name) ? (string) $notifiable->name : 'Traveller';

        $tokens = array_merge($this->stringifyMeta($this->meta), [
            'recipient_name' => $recipientName,
            'action_url' => (string) ($this->actionUrl ?? ''),
            'route' => (string) ($this->meta['route_summary'] ?? $this->meta['route'] ?? ''),
        ]);

        if ($this->useRawContent) {
            $rawLines = array_values(array_filter(array_map(
                static fn ($l) => trim((string) $l),
                $this->lines
            )));
            $rendered = [
                'subject' => trim($this->title) !== '' ? $this->title : config('app.name', 'Intercity Wheels'),
                'lines' => $rawLines !== [] ? $rawLines : [$this->message],
            ];
        } else {
            $rendered = PlatformSetting::resolveEmailTemplate(
                $this->event,
                $tokens,
                $this->title,
                $this->message,
                $this->lines
            );
        }

        $mail = (new MailMessage)
            ->subject($rendered['subject'])
            ->greeting('Hello '.$recipientName.',');

        // Attach event-level and global CC recipients if configured and not matching primary recipient
        $primaryEmail = strtolower(trim((string) ($notifiable->email ?? ($notifiable->routes['mail'] ?? ''))));
        $ccEmails = PlatformSetting::getEventCcEmails($this->event);
        $filteredCc = array_filter($ccEmails, fn ($cc) => strtolower(trim($cc)) !== $primaryEmail);
        if ($filteredCc !== []) {
            $mail->cc(array_values($filteredCc));
        }

        foreach ($rendered['lines'] as $line) {
            $mail->line($line);
        }

        if ($this->actionLabel && $this->actionUrl) {
            $mail->action($this->actionLabel, $this->actionUrl);
        }

        return $mail->line('Thank you for travelling with '.config('app.name', 'Intercity Wheels').'.');
    }

    private function notifiableHasVerifiedEmail(object $notifiable): bool
    {
        $email = trim((string) ($notifiable->email ?? ''));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        if (method_exists($notifiable, 'hasVerifiedEmail')) {
            return (bool) $notifiable->hasVerifiedEmail();
        }

        return ! empty($notifiable->email_verified_at);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, scalar>
     */
    private function stringifyMeta(array $meta): array
    {
        $out = [];
        foreach ($meta as $k => $v) {
            if (is_scalar($v)) {
                $out[(string) $k] = $v;
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => $this->event,
            'category' => $this->category,
            'title' => $this->title,
            'message' => $this->message,
            'meta' => $this->meta,
            'action_url' => $this->actionUrl,
            'action_label' => $this->actionLabel,
        ];
    }
}
