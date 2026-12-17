<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Alerte crédit SMS NEXAH bas (crédit partagé avec GFS) : mail + SMS aux numéros de supervision,
// au plus une fois par 24 h. Seuil : SMS_LOW_CREDIT_THRESHOLD (défaut 50).
Artisan::command('sms:check-credit', function () {
    $service = new \App\Services\NexahSmsService();
    $credit = $service->credit();
    if ($credit === null) {
        $this->error('Crédit SMS illisible');
        return;
    }
    $threshold = (int) env('SMS_LOW_CREDIT_THRESHOLD', 50);
    $this->info("Crédit SMS : {$credit} (seuil {$threshold})");
    if ($credit >= $threshold || \Illuminate\Support\Facades\Cache::has('sms_low_credit_alerted')) {
        return;
    }
    \Illuminate\Support\Facades\Cache::put('sms_low_credit_alerted', true, now()->addDay());
    $text = "Estuaire Eat: il ne reste que {$credit} SMS sur le compte NEXAH (partage avec GFS). Rechargez sur smsvas.com.";
    try {
        \Illuminate\Support\Facades\Mail::raw($text, fn ($m) => $m
            ->to(env('SMS_LOW_CREDIT_EMAIL', config('mail.from.address')))
            ->subject("Crédit SMS bas : {$credit} restants"));
    } catch (\Throwable $e) {
        \App\Services\NexahSmsService::log()->error('Alerte crédit SMS : mail impossible', ['error' => $e->getMessage()]);
    }
    if ($credit > 0) {
        $service->send(config('services.nexah.order_alert_phones', []), $text);
    }
    \App\Services\NexahSmsService::log()->warning('Alerte crédit SMS bas envoyée', ['credit' => $credit]);
})->purpose('Vérifie le crédit SMS NEXAH et alerte quand il est bas');

\Illuminate\Support\Facades\Schedule::command('sms:check-credit')->hourly();
