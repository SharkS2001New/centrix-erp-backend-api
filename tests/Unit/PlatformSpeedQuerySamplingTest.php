<?php

namespace Tests\Unit;

use App\Services\Platform\Speed\PlatformSpeedHistogram;
use App\Services\Platform\Speed\PlatformSpeedMetricsRecorder;
use App\Services\Platform\Speed\PlatformSpeedQueryTracker;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Mockery;
use Tests\TestCase;

class PlatformSpeedQuerySamplingTest extends TestCase
{
    public function test_unsampled_request_skips_query_fingerprinting(): void
    {
        config([
            'platform_speed.db_listen' => true,
            'platform_speed.sample_rate' => 0.0,
        ]);
        $recorder = new PlatformSpeedMetricsRecorder(app(PlatformSpeedHistogram::class));
        $tracker = Mockery::mock(PlatformSpeedQueryTracker::class, [$recorder])
            ->makePartial();
        $tracker->shouldNotReceive('fingerprint');

        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getName')->andReturn('testing');

        $tracker->enableForRequest();
        $tracker->handle(new QueryExecuted('select * from products', [], 1.0, $connection));
        $tracker->disable();
    }

    public function test_direct_query_recording_keeps_its_sampling_behavior(): void
    {
        $recorder = new PlatformSpeedMetricsRecorder(app(PlatformSpeedHistogram::class));
        config([
            'platform_speed.db_listen' => true,
            'platform_speed.sample_rate' => 0.0,
        ]);
        $this->assertFalse($recorder->shouldSampleQuery());

        config(['platform_speed.sample_rate' => 1.0]);
        $this->assertTrue($recorder->shouldSampleQuery());
    }

    public function test_sampled_request_still_tracks_n_plus_one_patterns(): void
    {
        config([
            'platform_speed.db_listen' => true,
            'platform_speed.sample_rate' => 1.0,
            'platform_speed.slow_query_ms' => 500,
            'platform_speed.n_plus_one_threshold' => 8,
        ]);
        $recorded = [];
        $recorder = Mockery::mock(PlatformSpeedMetricsRecorder::class);
        $recorder->shouldReceive('shouldSampleQuery')->once()->andReturn(true);
        $recorder->shouldReceive('recordSampledQuery')
            ->times(8)
            ->andReturnUsing(function (...$arguments) use (&$recorded): void {
                $recorded[] = $arguments;
            });
        $tracker = new PlatformSpeedQueryTracker($recorder);

        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getName')->andReturn('testing');

        $tracker->enableForRequest();
        for ($index = 0; $index < 8; $index += 1) {
            $tracker->handle(
                new QueryExecuted('select * from products where id = ?', [1], 1.0, $connection),
            );
        }
        $tracker->disable();

        $this->assertFalse($recorded[6][4]);
        $this->assertTrue($recorded[7][4]);
    }
}
