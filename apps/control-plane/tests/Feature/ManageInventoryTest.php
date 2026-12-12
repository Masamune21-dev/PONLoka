<?php

namespace Tests\Feature;

use App\Application\Commands\PollLedger;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ManageInventoryTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    private object $olt;

    private array $data;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->actingAs(User::firstOrFail())->withoutVite();
        $this->olt = DB::table('olts')->where('model', 'C300')->first();
        $this->path = '/t/'.$this->olt->tenant_id.'/olts';
        $this->data = ['name' => 'OLT-TEST', 'site_id' => $this->olt->site_id, 'vendor' => 'ZTE', 'model' => 'C300', 'chassis_serial' => 'ABC', 'rack' => 'A2', 'firmware' => 'Test'];
    }

    public function test_manual_device_isolated_from_polling_and_conflict_checked(): void
    {
        $this->post($this->path, $this->data)->assertStatus(303);
        $id = DB::table('olts')->where('name', 'OLT-TEST')->sole()->id;
        $this->assertFalse(app(PollLedger::class)->targets()->where('o.id', $id)->exists());
        $this->assertSame(2, app(PollLedger::class)->targets()->count());
        $this->postJson($this->path, ['name' => 'olt-test'] + $this->data)->assertJsonValidationErrors('name');
        $this->postJson($this->path, ['name' => 'Other'] + $this->data)->assertJsonValidationErrors('chassis_serial');
        $edit = ['name' => 'New Name', 'revision' => 0] + $this->data;
        $this->patch($this->path.'/'.$id, $edit)->assertStatus(303);
        $this->patchJson($this->path.'/'.$id, $edit)->assertJsonValidationErrors('revision');
        $this->assertDatabaseHas('olts', ['id' => $id, 'name' => 'New Name', 'inventory_only' => true]);
        $this->assertDatabaseCount('inventory_changes', 2);
        $this->get($this->path.'/'.$id)->assertInertia(fn ($p) => $p->has('inventoryChanges', 2));
        DB::table('site_grants')->where('ability', 'inventory.manage')->delete();
        $this->get($this->path.'/'.$id)->assertInertia(fn ($p) => $p->has('inventoryChanges', 0));
    }

    public function test_managed_device_preserves_driver_and_site(): void
    {
        $this->patch($this->path.'/'.$this->olt->id, ['revision' => 0, 'vendor' => 'Other', 'model' => 'X', 'site_id' => 'invalid'] + $this->data)->assertStatus(303);
        $this->assertDatabaseHas('olts', ['id' => $this->olt->id, 'vendor' => 'ZTE', 'model' => 'C300', 'site_id' => $this->olt->site_id, 'rack' => 'A2']);
    }

    public function test_manual_port_creation_is_disabled_and_label_is_scoped_to_parent(): void
    {
        $path = $this->path.'/'.$this->olt->id.'/ports';
        $this->postJson($path, ['slot' => 3, 'first' => 2, 'last' => 5])->assertStatus(405);
        $this->assertDatabaseCount('pon_ports', 4);
        $port = DB::table('pon_ports')->where('olt_id', $this->olt->id)->first();
        $data = ['revision' => 0, 'description' => 'Area Timur'];
        $this->patch($path.'/'.$port->id, $data)->assertStatus(303);
        $this->patchJson($path.'/'.$port->id, $data)->assertJsonValidationErrors('revision');
        $other = DB::table('olts')->where('model', 'C320')->value('id');
        $this->patchJson($this->path.'/'.$other.'/ports/'.$port->id, $data)->assertNotFound();
        $this->get($path)->assertInertia(fn ($p) => $p->has('ports', 2));
        $this->assertDatabaseHas('pon_ports', ['id' => $port->id, 'description' => 'Area Timur']);
        $this->assertDatabaseCount('inventory_changes', 1);
    }

    public function test_site_grants_are_required_for_each_write(): void
    {
        DB::table('site_grants')->where('site_id', $this->olt->site_id)->where('ability', 'inventory.manage')->delete();
        $this->postJson($this->path, $this->data)->assertForbidden();
        $this->patchJson($this->path.'/'.$this->olt->id, $this->data)->assertNotFound();
        $this->postJson($this->path.'/'.$this->olt->id.'/ports', ['slot' => 2, 'first' => 1, 'last' => 4])->assertStatus(405);
        $this->get($this->path)->assertInertia(fn ($p) => $p->has('managedSites', 1));
        $this->assertDatabaseCount('inventory_changes', 0);
    }
}
