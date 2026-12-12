<?php

namespace Tests\Feature;

use App\Application\Commands\PollLedger;
use App\Infrastructure\Agent\LabExchange;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AgentTest extends TestCase
{
    use RefreshDatabase;

    private LabExchange $exchange;

    private object $olt;

    private array $pins;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->seed();
        $this->exchange = app(LabExchange::class);
        $this->pins = ['C300' => hash('sha256', 'one'), 'C320' => hash('sha256', 'two')];
        $this->exchange->handle(['route' => 'enroll', 'pins' => $this->pins]);
        $this->olt = DB::table('olts')->where('model', 'C300')->first();
        $this->url = '/t/'.$this->olt->tenant_id.'/lab/'.$this->olt->id;
    }

    private function claim(?string $pin = null): array
    {
        return $this->exchange->handle(['route' => 'leases/claim', 'fingerprint' => $pin ?? $this->pins['C300'], 'body' => ['schema_version' => 1, 'slots' => 1, 'types' => ['poll.status']]]);
    }

    private function sampleResult(array $lease): array
    {
        $rows = json_decode(file_get_contents(base_path('../../engine/fixtures/normalized.json')), true, flags: JSON_THROW_ON_ERROR);

        return ['route' => 'leases/'.$lease['lease_id'].'/complete', 'fingerprint' => $this->pins['C300'], 'body' => [
            'schema_version' => 1, 'lease_id' => $lease['lease_id'], 'attempt_id' => $lease['attempt_id'], 'fence' => $lease['fence'], 'seq' => 1,
            'coverage' => 'complete', 'job_id' => $lease['job']['id'], 'olt_id' => $lease['job']['olt_id'],
            'rows' => array_values(array_filter($rows, fn ($row) => $row['model'] === 'C300')),
            'snmp' => ['sys_name' => 'LAB-C300', 'sys_object_id' => '1.3.6.1.4.1.8072.3.2.10', 'uptime_ticks' => 1234],
        ]];
    }

    public function test_authenticated_observation_and_duplicate(): void
    {
        $lease = $this->claim()[0];
        $this->assertSame($this->olt->id, $lease['job']['olt_id']);
        $result = $this->sampleResult($lease);
        $ack = $this->exchange->handle($result);
        $this->assertSame(8, $ack['observations']);
        $this->assertSame($ack, $this->exchange->handle($result));
        $this->assertDatabaseHas('lab_agents', ['olt_id' => $this->olt->id, 'uptime_ticks' => 1234]);
        $this->assertSame(8, DB::table('onus')->where('version', 2)->count());
        $this->assertSame([], $this->claim());
    }

    public function test_unrecognized_certificate(): void
    {
        $this->expectExceptionMessage('AGENT_UNKNOWN');
        $this->claim(str_repeat('0', 64));
    }

    public function test_reject_other_agent_and_invalid_observation(): void
    {
        $result = $this->sampleResult($this->claim()[0]);
        foreach (['SCOPE_MISMATCH', 'INVALID_SNMP_RESULT'] as $error) {
            $invalid = $result;
            if ($error === 'SCOPE_MISMATCH') {
                $invalid['fingerprint'] = $this->pins['C320'];
            } else {
                $invalid['body']['snmp']['sys_name'] = 'LAB-C320';
            }
            try {
                $this->exchange->handle($invalid);
                $this->fail('Invalid observation accepted');
            } catch (DomainException $e) {
                $this->assertSame($error, $e->getMessage());
            }
        }
        $this->assertSame(16, DB::table('onus')->where('version', 1)->count());
    }

    public function test_failed_snmp_preserves_data_and_deduplicates(): void
    {
        $result = $this->sampleResult($this->claim()[0]);
        unset($result['body']['snmp']);
        $result['body']['coverage'] = 'failed';
        $result['body']['error_code'] = 'DEVICE_TIMEOUT';
        $result['body']['rows'] = [];
        $ack = $this->exchange->handle($result);
        $this->assertNull($ack['observations']);
        $this->assertSame($ack, $this->exchange->handle($result));
        $this->assertDatabaseHas('poll_jobs', ['state' => 'failed', 'error_code' => 'DEVICE_TIMEOUT']);
        $this->assertDatabaseCount('onu_samples', 0);
        $this->assertDatabaseHas('olts', ['id' => $this->olt->id, 'last_success_at' => $this->olt->last_success_at]);
        $this->assertSame(16, DB::table('onus')->where('version', 1)->count());
    }

    public function test_pause_resume_manual_poll_and_access_control(): void
    {
        $this->actingAs(User::firstOrFail());
        $request = ['action' => 'pause', 'revision' => 1, 'request_id' => (string) Str::uuid()];
        $this->post($this->url, $request)->assertStatus(303);
        $this->post($this->url, $request)->assertStatus(303);
        $this->assertDatabaseCount('lab_actions', 1);
        $this->assertSame([], $this->claim());
        $request['action'] = 'resume';
        $this->post($this->url, $request)->assertConflict();
        $request['request_id'] = (string) Str::uuid();
        $this->post($this->url, $request)->assertSessionHasErrors('revision');
        $request['revision'] = 2;
        $this->post($this->url, $request)->assertStatus(303);
        $request = ['action' => 'refresh', 'revision' => 3, 'request_id' => (string) Str::uuid()];
        $this->post($this->url, $request)->assertStatus(303);
        $this->assertDatabaseHas('poll_jobs', ['state' => 'queued', 'olt_id' => $this->olt->id]);
        $this->assertNull(app(PollLedger::class)->claim($this->olt->site_id));
        DB::table('site_grants')->where('ability', 'lab.poll')->delete();
        $this->post($this->url, $request)->assertForbidden();
        DB::table('site_grants')->delete();
        $this->post($this->url, $request)->assertNotFound();
    }
}
