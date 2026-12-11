<?php

namespace App\Notifications\Channels;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TelegramChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        $chatId = (string) ($notifiable->telegram_chat_id ?? '');

        if ($chatId === '') {
            return;
        }

        $this->sendToChat($chatId, $notification->toTelegram($notifiable));
    }

    public function sendToChat(string $chatId, string $text): void
    {
        $token = config('services.telegram.bot_token');

        if (blank($token) || blank($chatId)) {
            return;
        }

        // Errors are rethrown without the URL, which contains the bot token.
        try {
            $response = Http::timeout(10)->asJson()->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $text,
                'disable_web_page_preview' => true,
            ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Could not reach Telegram.');
        }

        if ($response->failed()) {
            throw new RuntimeException("Telegram refused the message (HTTP {$response->status()}).");
        }
    }
}
