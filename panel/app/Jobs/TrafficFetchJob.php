<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class TrafficFetchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $data;
    protected $server;
    protected $protocol;
    protected $timestamp;
    public $tries = 1;
    public $timeout = 20;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct(array $server, array $data, $protocol, int $timestamp)
    {
        $this->onQueue('traffic_fetch');
        $this->server = $server;
        $this->data = $data;
        $this->protocol = $protocol;
        $this->timestamp = $timestamp;
    }

    public function handle(): void
    {
        $rate = $this->server['rate'];
        $updatedAt = time();
        DB::transaction(function () use ($rate, $updatedAt): void {
            $traffic = $this->data;
            ksort($traffic, SORT_NUMERIC);
            foreach ($traffic as $uid => [$upload, $download]) {
                User::where('id', $uid)->incrementEach(
                    ['u' => $upload * $rate, 'd' => $download * $rate],
                    ['t' => $updatedAt]
                );
            }
        }, 3);
    }
}
