<?php

namespace Tests\Unit;

use App\Infrastructure\Agent\ZteOptics;
use PHPUnit\Framework\TestCase;

final class ZteOpticsTest extends TestCase
{
    public function test_dual_columns_missing_rx_and_device_thresholds(): void
    {
        $data = ZteOptics::parse('gpon-olt_1/1/1', <<<'OUTPUT'
Optical module information:gpon-olt_1/1/1
 Vendor-Name : Test Vendor      Vendor-Pn : LAB-123
 Vendor-Sn : 012345             Module-Type : SFP/SFP+
 RxPower : N/A                  TxPower : 0.0(dbm)
 TxBias-Current : 4.5 (mA)     Laser-Rate : 25(100Mb/s)
 Temperature : 64.5 (c)         Supply-Vol : 3.21(v)
 Temperature-Upper : 60 (c)     Temperature-Lower : -5(c)
OUTPUT);
        $this->assertSame('present', $data['state']);
        $this->assertSame(['temperature'], $data['warnings']);
        $this->assertArrayNotHasKey('rxpower', $data['values']);
        $this->assertSame(0.0, $data['values']['txpower']);
        $this->assertSame('Test Vendor', $data['values']['vendor-name']);
        $this->assertSame('012345', $data['values']['vendor-sn']);
        $this->assertSame(3.21, $data['values']['supply-vol']);
    }

    public function test_unrecognized_data_does_not_imply_absence(): void
    {
        $name = 'xgei_1/19/1';
        $this->assertSame('absent', ZteOptics::parse($name, 'Optical module is not present')['state']);
        $this->assertSame('unknown', ZteOptics::parse($name, '% Invalid command')['state']);
        $this->assertSame('unknown', ZteOptics::parse($name, "Optical module information:xgei_1/19/2\n RxPower : -11(dbm)")['state']);
    }
}
