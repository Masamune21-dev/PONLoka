<?php

namespace App;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class TelegramAlerts
{
    public function dispatch(): void
    {
        $items = DB::table('telegram_queue as q')->join('nms_settings as s', 's.tenant_id', '=', 'q.tenant_id')->join('los_alarms as a', 'a.id', '=', 'q.alarm_id')->join('bindings as b', 'b.id', '=', 'a.binding_id')->join('olts as o', 'o.id', '=', 'b.olt_id')->join('onus as n', 'n.id', '=', 'b.onu_id')->whereColumn('o.tenant_id', 's.tenant_id')->where('q.available_at', '<=', now())->where('q.attempts', '<', 3)->orderBy('q.id')->limit(10)->get(['q.*', 's.chat', 's.token', 's.telegram', 's.recovery', 'a.silenced_until', 'a.opened_at', 'a.resolved_at', 'o.name', 'b.slot', 'b.port', 'b.onu_index', 'n.serial']);
        foreach ($items as $item) {
            $row = DB::table('telegram_queue')->where('id', $item->id);
            $resolved = $item->event === 'resolved';
            if (! $item->telegram || ($resolved && ! $item->recovery) || $item->silenced_until > time() || (! $resolved && $item->resolved_at)) {
                $row->delete();

                continue;
            }
            if (! (clone $row)->where('attempts', $item->attempts)->update(['attempts' => $item->attempts + 1, 'available_at' => now()->addMinutes(2)])) {
                continue;
            }
            $time = now('Asia/Jakarta')->setTimestamp($resolved ? $item->resolved_at : $item->opened_at)->format('d/m/Y H:i:s');
            $text = 'PONLoka · '.($resolved ? 'Pulih' : 'LOS')."\n$item->name · $item->slot/$item->port/$item->onu_index\n$item->serial\n$time WIB";
            try {
                $result = Http::timeout(4)->withoutRedirecting()->post('https://api.telegram.org/bot'.Crypt::decryptString($item->token).'/sendMessage', ['chat_id' => $item->chat, 'text' => $text]);
                if ($result->successful() && $result->json('ok') === true) {
                    $row->delete();
                }
            } catch (\Throwable) {
                // Transport exceptions may contain the bot token. Leave the item for retry.
            }
        }
    }
}
