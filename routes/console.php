<?php

use App\Services\PenugasanPembimbingService;
use App\Services\PerpindahanUnitService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command(
    'siamag:apply-scheduled-changes',
    function (PerpindahanUnitService $perpindahanService, PenugasanPembimbingService $penugasanService): void {
        $perpindahanCount = $perpindahanService->applyDue();
        $penugasanCount = $penugasanService->applyDue();

        $this->info("Processed {$perpindahanCount} participant transfers and {$penugasanCount} supervisor assignments.");
    }
)->purpose('Apply due participant transfers and supervisor assignments')
    ->everyMinute()
    ->withoutOverlapping(5);
