<?php

namespace App\Console\Commands;

use App\Services\Update\PlayerFetcher;
use Illuminate\Console\Command;

class FetchPlayer extends Command
{
    protected $signature = 'signage:fetch-player';

    protected $description = 'Download the Android player APK from the latest GitHub release';

    public function handle(PlayerFetcher $fetcher): int
    {
        $r = $fetcher->fetch();
        if (! $r['ok']) {
            $this->error($r['error']);

            return self::FAILURE;
        }
        $this->info('Player '.$r['version'].' saved to storage/app/player/signage-player.apk');

        return self::SUCCESS;
    }
}
