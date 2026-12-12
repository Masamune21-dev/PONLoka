<?php

namespace App;

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class Audit
{
    public static function session(Request $request, string $action): void
    {
        $actor = $request->user();
        $tenant = DB::table('site_grants as g')->join('sites as s', 's.id', '=', 'g.site_id')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->where('g.user_id', $actor->id)->where('g.ability', 'inventory.read')->orderBy('t.simulation')->orderBy('s.tenant_id')->value('s.tenant_id');
        if ($tenant) {
            DB::table('nms_audit')->insert(['tenant_id' => $tenant, 'actor' => $actor->email, 'action' => $action, 'status' => 302, 'created_at' => now()]);
        }
    }

    public function __invoke(RequestHandled $event): void
    {
        $r = $event->request;
        $tenant = $r->route('tenant');
        if (! $tenant || ($r->isMethodSafe() && (! $r->route('format') || $r->route('format') === 'preview')) || ! ($actor = $r->user())) {
            return;
        }
        if (! DB::table('site_grants as g')->join('sites as s', 's.id', '=', 'g.site_id')->where('s.tenant_id', $tenant)->where('g.user_id', $actor->id)->exists()) {
            return;
        }
        $action = $r->route()->getName() ?? $r->route()->uri();
        $target = $r->route('port') ?? $r->route('id') ?? $r->route('olt');
        if ($view = $r->route('module')) {
            $action = $view.'.'.($view === 'roles' && $r->boolean('remove') ? 'delete' : ($r->input('id') || $view === 'settings' ? 'update' : 'create'));
            $target = $r->integer('id') ?: ($event->response instanceof JsonResponse ? ($event->response->getData(true)['id'] ?? null) : null);
        } elseif ($format = $r->route('format')) {
            $action = 'export.'.$format;
            $target = $r->query('kind');
        } elseif ($r->route('action')) {
            $action = 'alarm.'.$r->route('action');
        } elseif (in_array($r->input('action'), ['pause', 'resume', 'refresh', 'disable', 'enable', 'delete', 'reboot', 'copy', 'register', 'bind', 'unbind'], true)) {
            $action = basename($action).'.'.$r->input('action');
        }
        $status = $event->response->getStatusCode();
        if ($r->hasSession() && $event->response->isRedirect() && $r->session()->has('errors')) {
            $status = 422;
        }
        DB::table('nms_audit')->insert(['tenant_id' => $tenant, 'actor' => $actor->email, 'action' => $action, 'target' => is_scalar($target) ? mb_substr((string) $target, 0, 120) : null, 'status' => $status, 'created_at' => now()]);
    }
}
