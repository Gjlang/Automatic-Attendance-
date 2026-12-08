<?php

namespace App\Notifications\Contracts;

/**
 * A notification that can be sent as plain text (WhatsApp, SMS, chat).
 *
 * To add a provider later: write a Laravel notification channel class with
 *   public function send(object $notifiable, \Illuminate\Notifications\Notification $n): void
 * that calls $n->toText($notifiable) and posts it to the provider (credentials from config/env, never in code),
 * give User a routeNotificationFor<Provider>() returning the phone number, and add the class to NOTIFY_CHANNELS.
 */
interface TextMessage
{
    public function toText(object $notifiable): string;
}
