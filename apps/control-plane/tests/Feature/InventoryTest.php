<?php

namespace Tests\Feature;

use App\Application\Commands\ReplayLab;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->seed();
        $this->operator = User::firstOrFail();
        $this->base = '/api/v2/tenants/'.DB::table('tenants')->value('id');
    }

    public function test_nested_inventory_checks_each_parent_and_preserves_scope(): void
    {
        $this->actingAs($this->operator)->withoutVite();
        $olt = DB::table('olts')->where('model', 'C300')->first();
        $ports = DB::table('pon_ports')->where('olt_id', $olt->id)->orderBy('port')->get();
        $other = DB::table('pon_ports')->where('olt_id', '!=', $olt->id)->first();
        $base = '/t/'.$olt->tenant_id.'/olts/'.$olt->id;
        $list = $base.'/ports/'.$ports[0]->id.'/onus';
        $this->get($base)->assertOk()->assertInertia(fn ($p) => $p->where('deviceInfo', true));
        $this->get($base.'/ports')->assertOk()->assertInertia(fn ($p) => $p->has('ports', 2)->where('ports.0.olt_id', $olt->id)->has('ports.0.members', 4));
        $empty = (string) Str::uuid();
        DB::table('pon_ports')->insert(['id' => $empty, 'olt_id' => $olt->id, 'slot' => 10, 'port' => 1]);
        $this->get($base.'/ports')->assertOk()->assertInertia(fn ($p) => $p->has('ports', 3)->where('ports.2.total', 0)->has('ports.2.members', 0));
        $this->get($base.'/ports/'.$empty.'/onus')->assertOk()->assertInertia(fn ($p) => $p->has('page.data', 0));
        $this->get($list.'?olt_id='.$other->olt_id.'&port_id='.$other->id)->assertOk()->assertInertia(fn ($p) => $p->has('page.data', 4)->where('page.data.0.binding.olt_id', $olt->id)->where('page.data.0.binding.address.onu_index', 1));
        $this->get($list.'?limit=2&page=2')->assertInertia(fn ($p) => $p->has('page.data', 2)
            ->where('page.data.0.binding.address.onu_index', 3)->where('page.meta.number', 2)
            ->where('page.meta.last', 2)->where('page.meta.total', 4));
        $this->get($list.'?limit=2&page=9&status=los')->assertInertia(fn ($p) => $p
            ->where('page.meta.number', 1)->where('page.meta.total', 1)->has('page.data', 1));
        $this->get($list.'?status=los')->assertOk()->assertInertia(fn ($p) => $p->has('page.data', 1));
        $this->get($base.'/ports/'.$other->id.'/onus')->assertNotFound();
        $onu = DB::table('bindings')->where('olt_id', $olt->id)->where('port', $ports[0]->port)->where('slot', $ports[0]->slot)->value('onu_id');
        $this->get($list.'/'.$onu)->assertOk();
        $this->get($base.'/ports/'.$ports[1]->id.'/onus/'.$onu)->assertNotFound();
        DB::table('site_grants')->where('site_id', $olt->site_id)->delete();
        $this->get($base)->assertNotFound();
        $this->get($list)->assertNotFound();
    }

    public function test_pon_pagination_orders_by_onu_index(): void
    {
        Sanctum::actingAs($this->operator, ['inventory.read']);
        $path = $this->base.'/onus?limit=2&port_id='.DB::table('pon_ports')->value('id');
        $cursor = $this->getJson($path)->assertOk()->assertJsonPath('data.1.binding.address.onu_index', 2)->json('meta.next_cursor');
        $this->getJson($path.'&cursor='.urlencode($cursor))->assertOk()->assertJsonPath('data.0.binding.address.onu_index', 3)->assertJsonPath('meta.has_more', false);
    }

    public function test_labels_are_searchable_only_within_the_current_inventory(): void
    {
        Sanctum::actingAs($this->operator, ['inventory.read']);
        $row = $this->getJson($this->base.'/onus?q=melati')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->getJson($this->base.'/onus/'.$row['id'])->assertJsonPath('data.identity.name', 'Klinik Melati')->assertJsonPath('data.identity.description', 'Meja pendaftaran');
        $this->getJson($this->base.'/onus?q=PENDAFTARAN')->assertJsonCount(1, 'data');
        $this->getJson($this->base.'/onus?q=%25')->assertJsonCount(0, 'data');
        $port = DB::table('pon_ports')->where('olt_id', $row['binding']['olt_id'])->where('port', 2)->value('id');
        $this->getJson($this->base.'/onus?q=melati&port_id='.$port)->assertJsonCount(0, 'data');
        DB::table('site_grants')->where('site_id', DB::table('olts')->where('id', $row['binding']['olt_id'])->value('site_id'))->delete();
        $this->getJson($this->base.'/onus?q=pendaftaran')->assertJsonCount(0, 'data');
    }

    public function test_label_edit_requires_permission_and_current_revision(): void
    {
        $this->actingAs($this->operator);
        $onu = DB::table('onus')->where('serial', 'ZTEG00000001')->first();
        $route = '/t/'.$onu->tenant_id.'/onus/'.$onu->id.'/label';
        $data = ['name' => 'Rumah Baru', 'description' => 'Area Utara', 'label_revision' => 0];
        $this->patch($route, $data)->assertStatus(303);
        $this->patchJson($route, $data)->assertUnprocessable();
        $this->assertDatabaseHas('onus', ['id' => $onu->id, 'name' => 'Rumah Baru', 'description' => 'Area Utara', 'label_revision' => 1, 'version' => $onu->version]);
        $this->patchJson($route, ['name' => str_repeat('X', 101)] + $data)->assertUnprocessable();
        $this->patch($route, ['name' => null, 'description' => null, 'label_revision' => 1])->assertStatus(303);
        DB::table('site_grants')->where('ability', 'onu.label')->delete();
        $this->patchJson($route, ['label_revision' => 2] + $data)->assertForbidden();
        $this->assertDatabaseHas('onus', ['id' => $onu->id, 'name' => null, 'description' => null, 'label_revision' => 2]);
    }

    public function test_guest_and_missing_ability(): void
    {
        $this->get('/')->assertOk()->assertSee('Landing');
        $this->get('/t/'.DB::table('tenants')->value('id'))->assertRedirect('/login');
        $this->getJson($this->base.'/summary')->assertUnauthorized()->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('status', 401);
        Sanctum::actingAs($this->operator, []);
        $this->getJson($this->base.'/summary')->assertForbidden();
    }

    public function test_scope_is_checked_on_every_read(): void
    {
        Sanctum::actingAs($this->operator, ['inventory.read']);
        $this->getJson($this->base.'/summary')->assertOk()->assertJsonPath('data.total', 16)->assertJsonPath('data.stale', 8)->assertJsonPath('data.counts.los', 2);
        $olt = DB::table('olts')->where('model', 'C300')->first();
        $id = DB::table('bindings')->where('olt_id', $olt->id)->value('onu_id');
        DB::table('site_grants')->where('site_id', $olt->site_id)->delete();
        $this->getJson($this->base.'/onus/'.$id)->assertNotFound();
        $this->getJson($this->base.'/summary')->assertJsonPath('data.total', 8);
        $this->getJson($this->base.'/olts')->assertJsonCount(1, 'data');
        $other = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $other, 'name' => 'Other']);
        $this->getJson('/api/v2/tenants/'.$other.'/onus')->assertNotFound();
        DB::table('site_grants')->delete();
        $this->getJson($this->base.'/summary')->assertNotFound();
    }

    public function test_cursor_integrity_and_filter_binding(): void
    {
        Sanctum::actingAs($this->operator, ['inventory.read']);
        $url = $this->base.'/onus?limit=1';
        $first = $this->getJson($url)->assertOk()->assertJsonPath('meta.has_more', true);
        $next = $url.'&cursor='.urlencode($first->json('meta.next_cursor'));
        $second = $this->getJson($next)->assertOk();
        $this->assertNotSame($first->json('data.0.id'), $second->json('data.0.id'));
        $this->getJson($next.'&status=los')->assertBadRequest();
        $this->getJson($url.'&cursor=bad')->assertBadRequest();
        $this->getJson($this->base.'/onus?limit=101')->assertUnprocessable();
    }

    public function test_identity_and_last_known_values(): void
    {
        Sanctum::actingAs($this->operator, ['inventory.read']);
        $row = $this->getJson($this->base.'/onus?q=zteg00000008')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->travel(10)->minutes();
        $this->getJson($this->base.'/onus/'.$row['id'])->assertOk()->assertHeader('X-Request-ID')
            ->assertJsonPath('data.optical.onu_rx_dbm', -33.008)->assertJsonPath('data.state.oper', 'online')->assertJsonPath('data.state.freshness', 'stale')->assertJsonPath('data.binding.revision', 1);
        $this->getJson($this->base.'/onus?status=los')->assertJsonCount(2, 'data')->assertJsonPath('data.0.optical.onu_rx_dbm', null);
    }

    public function test_browser_and_api_share_site_restrictions(): void
    {
        $this->withoutVite();
        $this->actingAs($this->operator);
        $path = '/t/'.DB::table('tenants')->value('id');
        $this->get($path)->assertOk();
        DB::table('site_grants')->delete();
        $this->get($path)->assertNotFound();
    }

    public function test_replay_preserves_identity_and_rejects_swapped_targets(): void
    {
        $rows = json_decode(file_get_contents(base_path('../../engine/fixtures/normalized.json')), true, flags: JSON_THROW_ON_ERROR);
        $lab = new ReplayLab;
        $id = DB::table('onus')->where('serial', $rows[0]['serial'])->value('id');
        $lab->apply($rows);
        $this->assertDatabaseHas('onus', ['id' => $id, 'version' => 2]);
        $this->assertDatabaseHas('bindings', ['onu_id' => $id, 'revision' => 1]);
        $rows[0]['oper'] = 'offline';
        $rows[15]['index'] = 99;
        try {
            $lab->apply($rows);
            $this->fail('Unexpected reassignment');
        } catch (\LogicException $e) {
            $this->assertSame('Lab binding changed', $e->getMessage());
        }
        $this->assertDatabaseHas('bindings', ['onu_id' => $id, 'oper' => 'online']);
        $this->assertDatabaseHas('onus', ['id' => $id, 'version' => 2]);
    }

    public function test_active_port_cannot_be_reused(): void
    {
        $binding = (array) DB::table('bindings')->first();
        $binding['id'] = Str::uuid();
        $binding['onu_id'] = DB::table('onus')->where('id', '!=', $binding['onu_id'])->value('id');
        $binding['revision'] = 2;
        $this->expectException(QueryException::class);
        DB::table('bindings')->insert($binding);
    }
}
