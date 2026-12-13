<?php

namespace App\Application\Queries;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Inventory
{
    private Builder $olts;

    private Builder $onus;

    private int $actor;

    public readonly object $tenant;

    public readonly array $filters;

    public const STATES = ['online', 'los', 'dying_gasp', 'offline', 'other', 'unknown'];

    public const DOWN_STATES = ['los', 'dying_gasp', 'offline'];

    public const STALE_SECONDS = 120;

    public function __construct(Request $request, string $tenant)
    {
        $this->actor = $request->user()->id;
        $sites = DB::table('site_grants as g')->join('sites as s', 's.id', '=', 'g.site_id')
            ->where('g.user_id', $request->user()->id)->where('g.ability', 'inventory.read')->where('s.tenant_id', $tenant);
        abort_unless($sites->exists(), 404);
        $this->tenant = DB::table('tenants')->find($tenant);
        $this->filters = $request->validate([
            'port_id' => 'nullable|uuid', 'q' => 'nullable|string|max:100', 'admin_state' => 'nullable|in:active,disabled', 'cause_code' => 'nullable|integer|between:0,2147483647', 'site_id' => 'nullable|uuid', 'olt_id' => 'nullable|uuid',
            'last_down' => 'nullable|in:'.implode(',', self::DOWN_STATES),
            'status' => 'nullable|in:'.implode(',', self::STATES), 'cursor' => 'nullable|string|max:2048',
            'limit' => 'nullable|integer|min:1|max:100',
        ]);
        $this->olts = DB::table('olts as o')->join('sites as s', 's.id', '=', 'o.site_id')
            ->whereIn('o.site_id', $sites->select('g.site_id'))->where('o.tenant_id', $tenant)
            ->when($request->input('site_id'), fn ($q, $site) => $q->where('o.site_id', $site));
        $this->onus = (clone $this->olts)->join('bindings as b', 'b.olt_id', '=', 'o.id')
            ->join('onus as n', 'n.id', '=', 'b.onu_id')->whereNull('b.ended_at');
    }

    public function incidents(): Incidents
    {
        return new Incidents(clone $this->olts, $this->actor);
    }

    public function ports(?string $oltId = null, ?string $portId = null)
    {
        if ($oltId) {
            (clone $this->olts)->where('o.id', $oltId)->firstOrFail();
        }
        $ports = (clone $this->olts)->join('pon_ports as p', 'p.olt_id', '=', 'o.id')
            ->leftJoin('bindings as b', fn ($j) => $j->on('b.olt_id', '=', 'p.olt_id')->on('b.slot', '=', 'p.slot')->on('b.port', '=', 'p.port')->whereNull('b.ended_at'))
            ->when($oltId, fn ($q) => $q->where('o.id', $oltId))->when($portId, fn ($q) => $q->where('p.id', $portId))
            ->select('p.id', 'p.slot', 'p.port', 'p.description', 'p.traffic', 'p.link_state', 'p.link_observed_at', 'p.inventory_revision', 'o.id as olt_id', 'o.poll_minutes', 'o.name as olt', 's.name as site')
            ->selectRaw("count(b.id) as total, sum(case when b.oper='online' then 1 else 0 end) as online, sum(case when b.oper='los' then 1 else 0 end) as los, sum(case when b.oper='dying_gasp' then 1 else 0 end) as dying_gasp,
            count(b.rx_dbm) as rx_count, min(b.rx_dbm) as min_rx, max(b.rx_dbm) as max_rx, min(b.observed_at) as observed_at")
            ->groupBy('p.id', 'p.slot', 'p.port', 'p.description', 'p.traffic', 'p.link_state', 'p.link_observed_at', 'p.inventory_revision', 'o.id', 'o.poll_minutes', 'o.name', 's.name')->orderBy('o.name')->orderBy('p.slot')->orderBy('p.port')->get()
            ->map(function ($port) {
                $port->type = 'pon';
                $sample = json_decode($port->traffic ?? 'null', true);
                $port->traffic = $sample ? array_intersect_key($sample, array_flip(['sampled_at', 'up_mbps', 'down_mbps'])) : null;
                $port->oper = $port->link_state ?? 'unknown';
                $port->link_observed_at = self::utc($port->link_observed_at);
                $port->observed_at = self::utc($port->observed_at);
                $port->freshness = self::freshness($port->observed_at, $port->poll_minutes);
                foreach (['min_rx', 'max_rx'] as $key) {
                    if ($port->$key !== null) {
                        $port->$key = (float) $port->$key;
                    }
                }

                return $port;
            });
        if ($portId) {
            abort_if($ports->isEmpty(), 404);
        }

        return $portId ? $ports->first() : $ports;
    }

    public function traffic(string $olt, string $interface, int $minutes): array
    {
        $device = (clone $this->olts)->where('o.id', $olt)->firstOrFail(['o.poll_minutes', 'o.site_id']);
        if (Str::isUuid($interface)) {
            $port = DB::table('pon_ports')->where(['olt_id' => $olt, 'id' => $interface])->firstOrFail(['slot', 'port']);
            $interface = "$port->slot/$port->port";
        } else {
            $site = \App\Application\Commands\ManageInventory::sites($this->tenant->id, $this->actor)->firstWhere('id', $device->site_id);
            abort_unless($site?->can_connect && preg_match('~^x?gei[_-]\d{1,3}/\d{1,3}/\d{1,3}$~D', $interface), 404);
        }
        $to = now()->timestamp;
        $from = $to - $minutes * 60;
        $samples = DB::table('port_traffic')->where(['olt_id' => $olt, 'interface' => $interface])
            ->whereBetween('sampled_at', [$from, $to])->orderBy('sampled_at')
            ->get(['sampled_at', 'interval_seconds', 'down_mbps', 'up_mbps']);

        return ['from' => $from, 'to' => $to, 'interval' => $device->poll_minutes * 60, 'samples' => $samples];
    }

    public function portDirectory(string $oltId)
    {
        $ports = $this->ports($oltId);
        $members = (clone $this->onus)->where('o.id', $oltId)
            ->orderBy('b.onu_index')->get(['n.serial', 'n.name', 'n.description', 'b.oper', 'b.slot', 'b.port'])
            ->groupBy(fn ($row) => $row->slot.'/'.$row->port);
        foreach ($ports as $port) {
            $port->members = $members->get($port->slot.'/'.$port->port, collect())
                ->map(fn ($row) => ['serial' => $row->serial, 'name' => $row->name, 'description' => $row->description, 'oper' => $row->oper]);
        }

        return $ports;
    }

    public function olts()
    {
        $counts = (clone $this->onus)->selectRaw("b.olt_id, count(*) as total, sum(case when b.oper='online' then 1 else 0 end) as online, sum(case when b.oper='los' then 1 else 0 end) as los")->groupBy('b.olt_id');

        return (clone $this->olts)->leftJoinSub($counts, 'c', 'c.olt_id', '=', 'o.id')->leftJoin('olt_connections as hw', 'hw.olt_id', '=', 'o.id')
            ->select('o.id', 'o.name', 'o.vendor', 'o.model', 's.name as site', 's.id as site_id', 'o.last_success_at', 'o.inventory_only', 'o.rack', 'o.chassis_serial', 'o.firmware', 'hw.detected_serial', 'hw.detected_firmware', 'hw.paused as polling_paused', 'o.poll_minutes', 'o.inventory_revision')
            ->selectRaw('coalesce(c.total,0) as total,coalesce(c.online,0) as online,coalesce(c.los,0) as los')
            ->orderBy('o.name')->orderBy('o.id')->get()->map(function ($o) {
                $o->polling_paused = $o->polling_paused === null ? null : (bool) $o->polling_paused;
                $o->inventory_only = (bool) $o->inventory_only;
                $o->last_success_at = self::utc($o->last_success_at);
                $o->freshness = self::freshness($o->last_success_at, $o->poll_minutes);

                return $o;
            });
    }

    public function changes(string $oltId)
    {
        return (clone $this->olts)->where('o.id', $oltId)
            ->whereIn('o.site_id', DB::table('site_grants')->where('user_id', $this->actor)->where('ability', 'inventory.manage')->select('site_id'))
            ->join('inventory_changes as c', 'c.olt_id', '=', 'o.id')->join('users as u', 'u.id', '=', 'c.actor_id')
            ->orderByDesc('c.created_at')->orderByDesc('c.id')->limit(20)
            ->get(['c.id', 'u.name as actor', 'c.action', 'c.changes', 'c.created_at'])
            ->map(function ($row) {
                $row->created_at = self::utc($row->created_at);
                $row->changes = json_decode($row->changes, true, flags: JSON_THROW_ON_ERROR);

                return $row;
            });
    }

    public function labAgents(int $userId)
    {
        if (! app()->environment('local', 'testing') || ! $this->tenant->simulation) {
            return [];
        }
        $allowed = DB::table('site_grants')->where('user_id', $userId)->where('ability', 'lab.poll')->pluck('site_id');
        $running = DB::table('poll_jobs')->whereIn('state', ['queued', 'leased'])->select('olt_id', 'state');

        return (clone $this->olts)->join('lab_agents as a', 'a.olt_id', '=', 'o.id')
            ->whereColumn('a.site_id', 'o.site_id')->leftJoinSub($running, 'r', 'r.olt_id', '=', 'o.id')
            ->orderBy('o.name')->get(['o.name', 'o.site_id', 'a.olt_id', 'a.paused', 'a.revision', 'a.observed_at', 'a.last_seen_at', 'a.sys_name', 'a.sys_object_id', 'a.uptime_ticks', 'a.last_error', 'r.state'])
            ->map(function ($row) use ($allowed) {
                $row->can_control = $allowed->containsStrict($row->site_id);
                $row->paused = (bool) $row->paused;
                $row->last_seen_at = self::utc($row->last_seen_at);
                $row->observed_at = self::utc($row->observed_at);

                return $row;
            });
    }

    public function operations(?string $id = null)
    {
        $jobs = (clone $this->olts)->join('poll_jobs as j', 'j.olt_id', '=', 'o.id')
            ->whereColumn('j.site_id', 'o.site_id')
            ->select('j.id', 'j.olt_id', 'o.name as olt', 's.name as site', 'j.state', 'j.attempts', 'j.queued_at', 'j.finished_at', 'j.observations', 'j.error_code')
            ->selectRaw("'poll.status' as type")
            ->orderByDesc('j.queued_at')->orderByDesc('j.id');
        $rows = $jobs->when($id, fn ($q) => $q->where('j.id', $id))->limit(50)->get()->map(function ($row) {
            $row->queued_at = self::utc($row->queued_at);
            $row->finished_at = self::utc($row->finished_at);

            return $row;
        });
        if (! $id) {
            return $rows;
        }
        abort_if($rows->isEmpty(), 404);
        $job = $rows->first();
        $job->timeline = DB::table('poll_attempts')->where('job_id', $id)->orderBy('fence')->get(['leased_at', 'expires_at', 'result_hash'])->map(fn ($a) => [
            'leased_at' => self::utc($a->leased_at), 'expires_at' => self::utc($a->expires_at), 'accepted' => $a->result_hash !== null,
        ]);

        return $job;
    }

    public function summary(): array
    {
        $groups = (clone $this->onus)->selectRaw('b.oper,count(*) as total, sum(case when b.observed_at is null or b.observed_at < (case o.poll_minutes when 2 then ? when 3 then ? when 5 then ? else ? end) then 1 else 0 end) as stale', array_map(fn ($m) => now()->subSeconds(self::STALE_SECONDS * $m), [2,3,5,1]))
            ->groupBy('b.oper')->get();

        return ['counts' => array_replace(array_fill_keys(self::STATES, 0), $groups->pluck('total', 'oper')->all()), 'stale' => $groups->sum('stale'), 'total' => $groups->sum('total')];
    }

    private static function utc(?string $time): ?string
    {
        return $time ? Carbon::parse($time)->utc()->toIso8601String() : null;
    }

    private static function freshness(?string $time, int $minutes): string
    {
        return ! $time ? 'unknown' : (Carbon::parse($time)->lt(now()->subSeconds(self::STALE_SECONDS * $minutes)->startOfSecond()) ? 'stale' : 'fresh');
    }

    private static function resource(object $r): array
    {
        $at = self::utc($r->observed_at);

        return ['id' => $r->id, 'version' => $r->version, 'identity' => ['serial' => $r->serial, 'name' => $r->name, 'description' => $r->description, 'label_revision' => $r->label_revision],
            'site' => $r->site, 'olt' => $r->olt, 'model' => $r->model,
            'binding' => ['id' => $r->binding_id, 'revision' => $r->revision, 'olt_id' => $r->olt_id,
                'address' => ['slot' => $r->slot, 'port' => $r->port, 'onu_index' => $r->onu_index]],
            'diagnostics' => ['type' => $r->onu_type, 'admin_state' => $r->admin_state, 'phase' => $r->phase_name, 'cause' => $r->olt_cause, 'cause_code' => $r->olt_cause_code],
            'state' => ['oper' => $r->oper, 'last_down' => $r->down_oper === null ? null : ['oper' => $r->down_oper, 'seen_at' => gmdate('c', $r->down_seen)], 'observed_at' => $at, 'freshness' => self::freshness($at, $r->poll_minutes)],
            'optical' => ['distance_m' => $r->distance_m, 'onu_tx_dbm' => $r->tx_dbm === null ? null : (float) $r->tx_dbm, 'onu_rx_dbm' => $r->rx_dbm === null ? null : (float) $r->rx_dbm, 'observed_at' => $at]];
    }

    private function rows(): Builder
    {
        return (clone $this->onus)->leftJoin('onu_last_down as d', 'd.binding_id', '=', 'b.id')->select('o.poll_minutes', 'b.distance_m', 'b.tx_dbm', 'b.onu_type', 'b.admin_state', 'b.phase_name', 'b.olt_cause', 'b.olt_cause_code', 'd.oper as down_oper', 'd.seen_at as down_seen', 'n.id', 'n.version', 'n.serial', 'n.name', 'n.description', 'n.label_revision', 's.name as site', 'o.name as olt', 'o.model', 'b.id as binding_id', 'b.revision', 'b.olt_id', 'b.slot', 'b.port', 'b.onu_index', 'b.oper', 'b.observed_at', 'b.rx_dbm');
    }

    public function history(string $id): OnuHistory
    {
        $this->detail($id);

        return new OnuHistory((clone $this->olts)->join('bindings as b', 'b.olt_id', '=', 'o.id')->where('b.onu_id', $id));
    }

    public function canLabel(string $id): bool
    {
        return (clone $this->onus)->where('n.id', $id)->whereIn('o.site_id',
            DB::table('site_grants')->where('user_id', $this->actor)->where('ability', 'onu.label')->select('site_id'))->exists();
    }

    public function detail(string $id): array
    {
        return self::resource($this->rows()->where('n.id', $id)->firstOrFail());
    }

    public function causes()
    {
        return (clone $this->onus)->whereNotNull('b.olt_cause_code')
            ->distinct()->orderBy('b.olt_cause_code')->get(['b.olt_cause_code as code', 'b.olt_cause as label']);
    }

    public function page(?int $number = null): array
    {
        $filters = $this->filters;
        $cursor = $filters['cursor'] ?? null;
        unset($filters['cursor']);
        ksort($filters);
        $scope = hash('sha256', json_encode([$this->tenant->id, $filters], JSON_THROW_ON_ERROR));
        $query = $this->rows();
        if ($number === null && $cursor !== null) {
            try {
                $decoded = json_decode(Crypt::decryptString($cursor), true, flags: JSON_THROW_ON_ERROR);
            } catch (DecryptException|\JsonException) {
                abort(400);
            }
            abort_unless(($decoded['scope'] ?? null) === $scope && Str::isUuid($decoded['id'] ?? null), 400);
            if (isset($filters['port_id'])) {
                abort_unless(isset($decoded['index']), 400);
                $query->where('b.onu_index', '>', $decoded['index']);
            } else {
                $query->where('n.id', '>', $decoded['id']);
            }
        }
        if (isset($filters['admin_state'])) {
            $query->where('b.admin_state', $filters['admin_state']);
        }
        if (isset($filters['cause_code'])) {
            $query->where('b.olt_cause_code', (int) $filters['cause_code']);
        }
        if (isset($filters['last_down'])) {
            $query->where('d.oper', $filters['last_down']);
        }
        if (isset($filters['status'])) {
            $query->where('b.oper', $filters['status']);
        }
        if (isset($filters['olt_id'])) {
            $query->where('o.id', $filters['olt_id']);
        }
        if (isset($filters['port_id'])) {
            $query->join('pon_ports as p', fn ($j) => $j->on('p.olt_id', '=', 'o.id')->on('p.slot', '=', 'b.slot')->on('p.port', '=', 'b.port'))->where('p.id', $filters['port_id']);
        }
        if (isset($filters['q'])) {
            $term = '%'.strtr(strtoupper($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (Builder $match) use ($term) {
                $match->orWhereRaw("UPPER(b.onu_type) LIKE ? ESCAPE '!'", [$term]);
                foreach (['serial', 'name', 'description'] as $column) {
                    $match->orWhereRaw("UPPER(n.$column) LIKE ? ESCAPE '!'", [$term]);
                }
            });
        }
        $limit = (int) ($filters['limit'] ?? 50);
        $query->orderBy(isset($filters['port_id']) ? 'b.onu_index' : 'n.id');
        if ($number !== null) {
            $total = (clone $query)->count();
            $last = max(1, (int) ceil($total / $limit));
            $number = min($number, $last);
            $rows = $query->forPage($number, $limit)->get();

            return ['data' => $rows->map(self::resource(...)), 'meta' => compact('total', 'number', 'last', 'limit')];
        }
        $rows = $query->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        if ($more) {
            $rows->pop();
        }

        return ['data' => $rows->map(self::resource(...)), 'meta' => ['has_more' => $more, 'next_cursor' => $more ? Crypt::encryptString(json_encode(['scope' => $scope, 'id' => $rows->last()->id, 'index' => $rows->last()->onu_index], JSON_THROW_ON_ERROR)) : null]];
    }
}
