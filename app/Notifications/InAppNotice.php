<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * An in-app notification (screen 19), stored in the notifications table.
 * The text is not stored: only a translation key and its parameters, so it shows in the language
 * the user reads it in. Parameters ending in _fr / _en hold both versions (e.g. an event title).
 *
 * kind: booking | event | promo | system (the tabs of screen 19); organizers also get sales | payout.
 */
class InAppNotice extends Notification
{
    use Queueable;

    public const KINDS = ['booking', 'event', 'promo', 'system', 'sales', 'payout'];

    public function __construct(
        public string $kind,
        public string $key,
        public array $params = [],
        public ?string $url = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => $this->kind, 'key' => $this->key, 'params' => $this->params, 'url' => $this->url];
    }

    /** Title and body of a stored notification in the current locale. */
    public static function render(array $data): array
    {
        $locale = app()->getLocale();
        $params = [];
        foreach ($data['params'] ?? [] as $name => $value) {
            if (preg_match('/^(.*)_(fr|en)$/', $name, $m)) {
                if ($m[2] === $locale || ! isset($params[$m[1]])) {
                    $params[$m[1]] = $value;
                }
            } else {
                $params[$name] = $value;
            }
        }
        $key = 'notifications.'.($data['key'] ?? 'unknown');

        return [
            'title' => __("$key.title", $params),
            'body' => trans_choice("$key.body", (int) ($params['count'] ?? 1), $params),
        ];
    }
}
