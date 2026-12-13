<?php

namespace App;

use App\Application\Queries\Inventory;
use Dompdf\Dompdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

class Reports
{
    public function __invoke(Request $request, string $tenant, string $format)
    {
        abort_unless(in_array('reports', Management::access($request, $tenant)), 403);
        $request->validate(['kind' => 'required|in:olts,ports,onus,alarms,polling', 'port_id' => 'nullable|uuid|prohibited_unless:kind,ports,onus,alarms', 'from' => 'nullable|date_format:Y-m-d', 'until' => 'nullable|date_format:Y-m-d', 'olt' => 'nullable|uuid', 'page' => 'nullable|integer|min:1|max:1000000']);
        $kind = $request->query('kind');
        $inventory = new Inventory($request, $tenant);
        $olts = $inventory->olts();
        if ($id = $request->query('olt')) {
            $olts = $olts->where('id', $id);
            abort_if($olts->isEmpty(), 404);
        }
        $portId = $request->query('port_id');
        $port = $portId ? $inventory->ports($id, $portId) : null;
        $stamp = fn ($v) => $v === null ? '—' : Carbon::parse($v, 'UTC')->setTimezone('Asia/Jakarta')->format('d/m/Y H:i:s');
        $columns = match ($kind) {
            'olts' => ['OLT', 'Lokasi', 'Model', 'Total ONU', 'Online', 'LOS', 'Polling WIB'],
            'ports' => ['OLT', 'Slot/PON', 'Deskripsi', 'Link', 'Total ONU', 'Online', 'LOS', 'Dying gasp'],
            'onus' => ['OLT', 'Slot/PON/ONU', 'Seri', 'Nama', 'Status', 'RX dBm', 'Observasi WIB'],
            'alarms' => ['OLT', 'Seri', 'Status', 'Mulai WIB', 'Pulih WIB', 'Slot/PON/ONU'],
            'polling' => ['OLT', 'Model', 'Status', 'Kode', 'Antre WIB', 'Selesai WIB']
        };
        $title = match ($kind) {
            'olts' => 'Inventaris OLT','ports' => 'Port PON','onus' => 'Status ONU','alarms' => 'Alarm LOS','polling' => 'Riwayat polling'
        };
        $page = $request->integer('page', 1);
        if ($kind === 'ports') {
            $ports = $port ? collect([$port]) : $inventory->ports($id);
            $total = $ports->count();
            $rows = ($format === 'preview' ? $ports->forPage($page, 25) : $ports)->values()->map(fn ($p) => [$p->olt, "$p->slot/$p->port", $p->description ?? '—', $p->oper, $p->total, $p->online, $p->los, $p->dying_gasp]);
        } elseif ($kind === 'olts') {
            $total = $olts->count();
            $rows = ($format === 'preview' ? $olts->forPage($page, 25) : $olts)->values()->map(fn ($o) => [$o->name, $o->site, $o->model, $o->total, $o->online, $o->los, $stamp($o->last_success_at)]);
        } else {
            $query = DB::table('olts as o')->whereIn('o.id', $olts->pluck('id'));
            if ($kind !== 'polling') {
                $query->join('bindings as b', 'b.olt_id', '=', 'o.id')->join('onus as n', 'n.id', '=', 'b.onu_id');
            }
            if ($port) {
                $query->where('b.olt_id', $port->olt_id)->where('b.slot', $port->slot)->where('b.port', $port->port);
            }
            if ($kind === 'onus') {
                $query->whereNull('b.ended_at')->orderBy('o.name')->orderBy('b.slot')->orderBy('b.port')->orderBy('b.onu_index')->orderBy('b.id')->select('o.name as olt', 'n.name', 'n.serial', 'b.slot', 'b.port', 'b.onu_index', 'b.oper', 'b.rx_dbm', 'b.observed_at');
            } else {
                if ($kind === 'alarms') {
                    $query->join('los_alarms as a', 'a.binding_id', '=', 'b.id')->select('o.name as olt', 'n.serial', 'a.state', 'a.opened_at', 'a.resolved_at', 'b.slot', 'b.port', 'b.onu_index')->orderByDesc('a.opened_at')->orderBy('a.id');
                } else {
                    $query->join('poll_jobs as j', 'j.olt_id', '=', 'o.id')->select('o.name as olt', 'j.model', 'j.state', 'j.error_code', 'j.queued_at', 'j.finished_at')->orderByDesc('j.queued_at')->orderBy('j.id');
                }
                $date = fn ($v) => Carbon::parse($v, 'Asia/Jakarta')->startOfDay();
                $from = $date($request->query('from') ?: now('Asia/Jakarta')->subDays(6));
                $end = $date($request->query('until') ?: now('Asia/Jakarta'))->addDay();
                abort_unless($end > $from, 422, 'Periksa rentang tanggal.');
                $title .= '   /   '.$from->format('d/m/Y').' – '.$end->copy()->subDay()->format('d/m/Y').' WIB';
                $field = $kind === 'alarms' ? 'a.opened_at' : 'j.queued_at';
                $query->where($field, '>=', $kind === 'alarms' ? $from->timestamp : $from->utc())->where($field, '<', $kind === 'alarms' ? $end->timestamp : $end->utc());
            }
            $total = $query->count();
            if ($format === 'preview') {
                $query->forPage($page, 25);
            }
            $rows = $query->cursor()->map(fn ($r) => match ($kind) {
                'onus' => [$r->olt, "$r->slot/$r->port/$r->onu_index", $r->serial, $r->name ?? '—', $r->oper, $r->rx_dbm ?? '—', $stamp($r->observed_at)],
                'alarms' => [$r->olt, $r->serial, $r->state, $stamp($r->opened_at), $stamp($r->resolved_at), "$r->slot/$r->port/$r->onu_index"],
                'polling' => [$r->olt, $r->model, $r->error_code === 'PAUSED' ? 'cancelled' : $r->state, $r->error_code ?? '—', $stamp($r->queued_at), $stamp($r->finished_at)]
            });
        }
        if ($format === 'preview') {
            return ['columns' => $columns, 'data' => $rows->all(), 'total' => $total, 'last_page' => max(1, ceil($total / 25))];
        }
        $name = 'PONLoka-'.$kind.'-'.now('Asia/Jakarta')->format('Ymd-Hi').'.'.$format;
        if ($format === 'pdf') {
            return $this->pdf($name, $title, $columns, $rows);
        }
        if ($format === 'csv') {
            return response()->streamDownload(function () use ($columns, $rows) {
                $fp = fopen('php://output', 'w');
                fwrite($fp, "\xEF\xBB\xBF");
                fputcsv($fp, $columns, ',', '"', '');
                foreach ($rows as $row) {
                    fputcsv($fp, array_map(fn ($v) => ! is_numeric($v) && preg_match('/^[\s\p{Z}]*[=+@-]/u', (string) $v) ? "'".$v : $v, $row), ',', '"', '');
                }
                fclose($fp);
            }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }
        $path = tempnam(sys_get_temp_dir(), 'pon');
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues($columns));
        foreach ($rows as $row) {
            $writer->addRow(new Row(array_map(fn ($v) => is_string($v) ? new StringCell($v, null) : Cell::fromValue($v), $row)));
        }
        $writer->close();

        return response()->download($path, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    private function pdf($name, $title, $columns, $rows)
    {
        // Draw directly on the PDF canvas to avoid building a large HTML table.
        $pdf = new Dompdf;
        $pdf->setPaper('A4', 'landscape');
        $pdf->loadHtml('<html><body></body></html>');
        $pdf->render();
        $c = $pdf->getCanvas();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $width = 780 / count($columns);
        $ink = [.05, .16, .24];
        $header = function () use ($title, $columns, $c, $font, $width, $ink) {
            $c->text(30, 22, 'PONLoka    /    '.$title, $font, 14, $ink);
            $c->text(750, 26, 'Hal. '.$c->get_page_number(), $font, 9, $ink);
            $c->filled_rectangle(26, 54, 790, 23, [.02, .36, .43]);
            foreach ($columns as $i => $cell) {
                $c->text(31 + $i * $width, 60, $cell, $font, 9, [1, 1, 1]);
            }
        };
        $header();
        $y = 82;
        $widths = [];
        foreach ($rows as $row) {
            $lines = [];
            foreach ($row as $i => $value) {
                $line = '';
                $used = 0;
                foreach (mb_str_split((string) $value) as $char) {
                    $w = $widths[$char] ??= $c->get_text_width($char, $font, 8);
                    if ($used + $w > $width - 8) {
                        $lines[$i][] = $line;
                        $line = '';
                        $used = 0;
                    }
                    $used += $w;
                    $line .= $char;
                }
                $lines[$i][] = $line;
            }
            $height = 11 * max(array_map('count', $lines)) + 9;
            if ($y + $height > 570) {
                $c->new_page();
                $header();
                $y = 82;
            }
            foreach ($lines as $i => $list) {
                foreach ($list as $j => $line) {
                    $c->text(31 + $width * $i, $y + $j * 11, $line, $font, 8, $ink);
                }
            }
            $y += $height;
            $c->line(26, $y - 5, 816, $y - 5, [.85, .9, .92], .5);
        }

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$name.'"']);
    }
}
