<?php

namespace App\Http\Controllers\System;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\System\HistoryResource;

class StatusController extends Controller
{
    public function memory($prefix = true)
    {
        // dd($this->getServerMemoryUsage(true));
        // Memory usage: 4.55 GiB / 23.91 GiB (19.013557664178%)
        $memUsage = $this->getServerMemoryUsage(false);
        $memory = [
            'free' => $this->getNiceFileSize($memUsage["free"], $prefix),
            'used' => $this->getNiceFileSize($memUsage["total"] - $memUsage["free"], $prefix),
            'total' => $this->getNiceFileSize($memUsage["total"], $prefix)
        ];

        return $memory;

    }

    // Returns used memory (either in percent (without percent sign) or free and overall in bytes)
    public function getServerMemoryUsage($getPercentage=true)
    {
        $memoryTotal = null;
        $memoryFree = null;

        if (stristr(PHP_OS, "win")) {
            // Get total physical memory (this is in bytes)
            $cmd = "wmic ComputerSystem get TotalPhysicalMemory";
            @exec($cmd, $outputTotalPhysicalMemory);

            // Get free physical memory (this is in kbytes!)
            $cmd = "wmic OS get FreePhysicalMemory";
            @exec($cmd, $outputFreePhysicalMemory);

            if ($outputTotalPhysicalMemory && $outputFreePhysicalMemory) {
                // Find total value
                foreach ($outputTotalPhysicalMemory as $line) {
                    if ($line && preg_match("/^[0-9]+\$/", $line)) {
                        $memoryTotal = $line;
                        break;
                    }
                }

                // Find free value
                foreach ($outputFreePhysicalMemory as $line) {
                    if ($line && preg_match("/^[0-9]+\$/", $line)) {
                        $memoryFree = $line;
                        $memoryFree *= 1024;  // convert from kbytes to bytes
                        break;
                    }
                }
            }
        }
        else
        {
            if (is_readable("/proc/meminfo"))
            {
                $stats = @file_get_contents("/proc/meminfo");

                if ($stats !== false) {
                    // Separate lines
                    $stats = str_replace(array("\r\n", "\n\r", "\r"), "\n", $stats);
                    $stats = explode("\n", $stats);

                    // Separate values and find correct lines for total and free mem
                    foreach ($stats as $statLine) {
                        $statLineData = explode(":", trim($statLine));

                        //
                        // Extract size — /proc/meminfo values are always in kB
                        //

                        // Total memory
                        if (count($statLineData) == 2 && trim($statLineData[0]) == "MemTotal") {
                            $memoryTotal = trim($statLineData[1]);
                            $memoryTotal = explode(" ", $memoryTotal);
                            $memoryTotal = $memoryTotal[0];
                            $memoryTotal *= 1024;  // convert from kbytes to bytes
                        }

                        // Free memory
                        if (count($statLineData) == 2 && trim($statLineData[0]) == "MemFree") {
                            $memoryFree = trim($statLineData[1]);
                            $memoryFree = explode(" ", $memoryFree);
                            $memoryFree = $memoryFree[0];
                            $memoryFree *= 1024;  // convert from kbytes to bytes
                        }
                    }
                }
            }
        }

        if (is_null($memoryTotal) || is_null($memoryFree)) {
            return null;
        } else {
            if ($getPercentage) {
                return (100 - ($memoryFree * 100 / $memoryTotal));
            } else {
                return array(
                    "total" => $memoryTotal,
                    "free" => $memoryFree,
                );
            }
        }
    }

    public function getNiceFileSize($bytes, $prefix=true) {
        if ($prefix) {
            $unit=array('B','KB','MB','GB','TB','PB');
            if ($bytes==0) return '0 ' . $unit[0];
            return @round($bytes/pow(1024,($i=floor(log($bytes,1024)))),2) .' '. (isset($unit[$i]) ? $unit[$i] : 'B');
        } else {
            // $unit=array('B','KiB','MiB','GiB','TiB','PiB');
            if ($bytes==0) return '0 ' . $unit[0];
            return @round($bytes/pow(1000,($i=floor(log($bytes,1000)))),2);
        }
    }

    public function cpu()
    {
        $cpuLoad = $this->getServerLoad();
        $cpu = [
            'cpu' => is_null($cpuLoad) ? 0 : $cpuLoad
        ];

        return $cpu;
    }

    public function getServerLoadLinuxData()
    {
        if (is_readable("/proc/stat"))
        {
            $stats = @file_get_contents("/proc/stat");

            if ($stats !== false)
            {
                // Remove double spaces to make it easier to extract values with explode()
                $stats = preg_replace("/[[:blank:]]+/", " ", $stats);

                // Separate lines
                $stats = str_replace(array("\r\n", "\n\r", "\r"), "\n", $stats);
                $stats = explode("\n", $stats);

                // Separate values and find line for main CPU load
                foreach ($stats as $statLine)
                {
                    $statLineData = explode(" ", trim($statLine));

                    // Found!
                    if
                    (
                        (count($statLineData) >= 5) &&
                        ($statLineData[0] == "cpu")
                    )
                    {
                        return array(
                            $statLineData[1],
                            $statLineData[2],
                            $statLineData[3],
                            $statLineData[4],
                        );
                    }
                }
            }
        }

        return null;
    }

    // Returns server load in percent (just number, without percent sign)
    public function getServerLoad()
    {
        $load = null;

        if (stristr(PHP_OS, "win"))
        {
            $cmd = "wmic cpu get loadpercentage /all";
            @exec($cmd, $output);

            if ($output)
            {
                foreach ($output as $line)
                {
                    if ($line && preg_match("/^[0-9]+\$/", $line))
                    {
                        $load = $line;
                        break;
                    }
                }
            }
        }
        else
        {
            if (is_readable("/proc/stat"))
            {
                // Collect 2 samples - each with 1 second period
                // See: https://de.wikipedia.org/wiki/Load#Der_Load_Average_auf_Unix-Systemen
                $statData1 = $this->getServerLoadLinuxData();
                sleep(1);
                $statData2 = $this->getServerLoadLinuxData();

                if
                (
                    (!is_null($statData1)) &&
                    (!is_null($statData2))
                )
                {
                    // Get difference
                    $statData2[0] -= $statData1[0];
                    $statData2[1] -= $statData1[1];
                    $statData2[2] -= $statData1[2];
                    $statData2[3] -= $statData1[3];

                    // Sum up the 4 values for User, Nice, System and Idle and calculate
                    // the percentage of idle time (which is part of the 4 values!)
                    $cpuTime = $statData2[0] + $statData2[1] + $statData2[2] + $statData2[3];

                    // Invert percentage to get CPU time, not idle time
                    $load = 100 - ($statData2[3] * 100 / $cpuTime);
                }
            }
        }

        return $load;
    }

    /**
     * Estado del servidor: disco, memoria, CPU, bases, colas y si está listo
     * para videos. `?actualizar=1` vuelve a medir lo que va cacheado 10 min.
     */
    public function server(Request $request, \App\Services\System\ServerHealth $health)
    {
        if ($request->boolean('actualizar')) {
            \Cache::forget('server_health_dirs_v1');
            \Cache::forget('server_health_dbs_v1');
            return redirect()->route('system.status.server');
        }

        return view('system.status.server', [
            's'  => $health->snapshot(),
            'h'  => $health,
        ]);
    }

    /** Salud de cada tienda: qué tiene sincronizado con el marketplace y qué le falta. */
    public function stores(Request $request, \App\Services\System\StoreHealth $health)
    {
        if ($request->boolean('actualizar')) {
            $health->snapshot(true);

            return redirect()->route('system.status.stores');
        }

        return view('system.status.stores', ['s' => $health->snapshot()]);
    }

    /**
     * Avisos a tiendas (2026-12-07): registro de lo que se detectó, a quién se
     * le avisó por WhatsApp y si lo resolvió. ?previa=1 simula el próximo
     * resumen sin enviar nada. Ver App\Services\System\StoreAlertService.
     */
    public function storeAlerts(Request $request, \App\Services\Marketplace\StoreContactResolver $contacts)
    {
        $estado = $request->get('estado') === 'resueltos' ? 'resueltos' : 'abiertos';
        $q = \App\Models\System\StoreAlert::query();
        $estado === 'resueltos'
            ? $q->whereNotNull('resolved_at')->where('resolved_at', '>=', now()->subDays(30))->orderByDesc('resolved_at')
            : $q->whereNull('resolved_at')->orderByRaw("level = 'bad' desc")->orderByDesc('notify')->orderBy('fqdn');
        $alerts = $q->limit(300)->get();

        $sinCelular = \App\Models\System\Client::with('hostname.website')->get()
            ->filter(fn ($c) => $c->hostname && !$c->locked && !$c->locked_tenant)
            ->filter(function ($c) use ($contacts) {
                try {
                    return empty($contacts->resolve($c)['phone']);
                } catch (\Throwable $e) {
                    return true;
                }
            })
            ->map(fn ($c) => ['nombre' => $c->name, 'fqdn' => $c->hostname->fqdn])
            ->values();

        $resumen = [
            'abiertos'  => \App\Models\System\StoreAlert::whereNull('resolved_at')->count(),
            'avisables' => \App\Models\System\StoreAlert::whereNull('resolved_at')->where('notify', true)->count(),
            'enviados7' => \App\Models\System\SystemWhatsAppLog::where('source', 'like', 'store_alerts%')->where('status', 'sent')->where('created_at', '>=', now()->subDays(7))->count(),
            'resueltos30' => \App\Models\System\StoreAlert::whereNotNull('resolved_at')->where('resolved_at', '>=', now()->subDays(30))->count(),
        ];

        $previa = $request->boolean('previa')
            ? app(\App\Services\System\StoreAlertService::class)->run('digest', true)['mensajes']
            : null;

        return view('system.status.store_alerts', compact('alerts', 'estado', 'sinCelular', 'resumen', 'previa'));
    }

    //para graficas
    public function history()
    {
        $alls = HistoryResource::take(30)->get();

        $labels = [];
        $cpu = [];
        $memory = [];
        foreach($alls as $row){
            $labels[] = $row->created_at->format('H:i');
            $cpu[] = $row->cpu_percent;
            $memory[] = $row->memory_used;
        }

        return [
            'labels' => $labels,
            'cpu' => $cpu,
            'memory' => $memory,
        ];
    }
}
