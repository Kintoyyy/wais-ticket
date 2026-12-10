<?php

namespace App\Notifications\Channels;

use App\Services\Pager\PagerException;
use App\Services\Pager\Semaphore;
use Illuminate\Notifications\Notification;

/** A text message to the person's mobile number, through Semaphore. */
class SmsChannel
{
    public function __construct(private Semaphore $semaphore) {}

    /** @throws PagerException */
    public function send(object $notifiable, Notification $notification): void
    {
        $number = Semaphore::number($notifiable->phone ?? null) ?? throw new PagerException('Their mobile number is missing or not a Philippine number.', refused: true);

        $this->semaphore->send($number, $notification->toSms($notifiable));
    }
}
