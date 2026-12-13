<?php

namespace Tests\Unit;

use App\Application\Commands\OltMeasurements;
use PHPUnit\Framework\TestCase;

class OltMeasurementsTest extends TestCase
{
    public function test_counter_intervals_and_resets(): void
    {
        $initial = (new OltMeasurements(['counter_time' => 100, 'counters' => [42 => ['in' => '100', 'out' => '100']]]))->traffic(42, null, '100');
        $this->assertNull(json_decode($initial, true)['up_mbps']);
        $measure = fn ($time, $up, $in, $index = 42) => json_decode((new OltMeasurements(['counter_time' => $time, 'counters' => [$index => ['in' => $in, 'out' => '15000100']]]))->traffic($index, $initial, $up), true);
        $this->assertEquals(1, $measure(160, '200', '7500100')['up_mbps']);
        $this->assertEquals(2, $measure(160, '200', '7500100')['down_mbps']);
        $this->assertSame(0, $measure(160, '200', '100')['up_mbps']);
        foreach ([[100, '200', '200'], [401, '200', '200'], [160, '10', '200'], [160, '200', '99'], [160, '200', '200', 43]] as $input) {
            $this->assertNull($measure(...$input)['up_mbps']);
        }
    }

    public function test_port_rates_use_the_configured_poll_interval(): void
    {
        $old = (new OltMeasurements(['counter_time' => 100, 'counters' => [42 => ['in' => '0', 'out' => '0']]]))->traffic(42, null, '100');
        $next = new OltMeasurements(['counter_time' => 400, 'counters' => [42 => ['in' => '37500000', 'out' => '0']]]);
        $this->assertNull(json_decode($next->traffic(42, $old, '30100', 1), true)['up_mbps']);
        $this->assertEquals(1, json_decode($next->traffic(42, $old, '30100', 5), true)['up_mbps']);
    }

    public function test_invalid_and_offline_optics(): void
    {
        $m = new OltMeasurements(['tx' => ['2.7.1' => 65535, '2.8.1' => 16000], 'distance' => ['1.7' => 65535, '1.8' => 800]]);
        $missing = ['distance_m' => null, 'tx_dbm' => null];
        $this->assertSame($missing, $m->optics(true, 1, 2, 7));
        $this->assertSame($missing, $m->optics(false, 1, 2, 8));
        $this->assertSame($missing, $m->optics(true, 2, 1, 8));
        $this->assertSame(['discovery_ok' => false],$m->discovery(null,[],[]));
    }
}
