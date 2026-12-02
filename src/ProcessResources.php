<?php

namespace Laravel\Horizon;

use Symfony\Component\Process\Process;
use Throwable;

class ProcessResources
{
    /**
     * Get the resident memory (in bytes) and CPU time (in seconds) of the given processes.
     *
     * Linux exposes both in /proc. Elsewhere "ps" is asked. Processes that are gone are left out.
     *
     * @param  array<int, int>  $pids
     * @return array<int, array{memory: int, cpu: float}>
     */
    public function get(array $pids)
    {
        $pids = array_values(array_unique(array_filter(
            array_map('intval', $pids), fn ($pid) => $pid > 0
        )));

        if (empty($pids)) {
            return [];
        }

        return PHP_OS_FAMILY === 'Linux' && is_dir('/proc')
            ? $this->fromProc($pids)
            : $this->fromPs($pids);
    }

    /**
     * Read the resources of the given processes from /proc.
     *
     * @param  array<int, int>  $pids
     * @return array<int, array{memory: int, cpu: float}>
     */
    protected function fromProc(array $pids)
    {
        $ticks = $this->clockTicks();

        $usage = [];

        foreach ($pids as $pid) {
            $status = @file_get_contents("/proc/{$pid}/status");
            $stat = @file_get_contents("/proc/{$pid}/stat");

            if ($status === false || $stat === false) {
                continue;
            }

            $memory = static::parseProcStatus($status);
            $cpu = static::parseProcStat($stat, $ticks);

            if (! is_null($memory) && ! is_null($cpu)) {
                $usage[$pid] = ['memory' => $memory, 'cpu' => $cpu];
            }
        }

        return $usage;
    }

    /**
     * Read the resources of the given processes from "ps".
     *
     * @param  array<int, int>  $pids
     * @return array<int, array{memory: int, cpu: float}>
     */
    protected function fromPs(array $pids)
    {
        try {
            $process = new Process(['ps', '-o', 'pid=,rss=,time=', '-p', implode(',', $pids)]);

            $process->setTimeout(5)->run();
        } catch (Throwable) {
            return [];
        }

        // "ps" fails when some of the processes are gone, but still lists the others...
        return static::parsePs($process->getOutput());
    }

    /**
     * Get the resident memory in bytes from the contents of /proc/{pid}/status.
     *
     * @param  string  $status
     * @return int|null
     */
    public static function parseProcStatus($status)
    {
        return preg_match('/^VmRSS:\s+(\d+)\s+kB/mi', $status, $matches)
            ? (int) $matches[1] * 1024
            : null;
    }

    /**
     * Get the user and system CPU time in seconds from the contents of /proc/{pid}/stat.
     *
     * The command name is in parentheses and may hold spaces, so the fields are counted after
     * it: the state is field 3, the user time field 14 and the system time field 15.
     *
     * @param  string  $stat
     * @param  int  $ticks
     * @return float|null
     */
    public static function parseProcStat($stat, $ticks = 100)
    {
        if (($end = strrpos($stat, ')')) === false) {
            return null;
        }

        $fields = preg_split('/\s+/', trim(substr($stat, $end + 1)));

        if (! isset($fields[12]) || ! ctype_digit($fields[11]) || ! ctype_digit($fields[12])) {
            return null;
        }

        return (float) ((int) $fields[11] + (int) $fields[12]) / max((int) $ticks, 1);
    }

    /**
     * Get the memory in bytes and CPU time in seconds of each process listed by "ps -o pid=,rss=,time=".
     *
     * @param  string  $output
     * @return array<int, array{memory: int, cpu: float}>
     */
    public static function parsePs($output)
    {
        $usage = [];

        foreach (preg_split('/\R/', trim($output)) as $line) {
            $columns = preg_split('/\s+/', trim($line));

            if (count($columns) !== 3 || ! ctype_digit($columns[0]) || ! ctype_digit($columns[1]) ||
                is_null($cpu = static::parseCpuTime($columns[2]))) {
                continue;
            }

            $usage[(int) $columns[0]] = ['memory' => (int) $columns[1] * 1024, 'cpu' => $cpu];
        }

        return $usage;
    }

    /**
     * Get the seconds of a CPU time shown by "ps", "[dd-]hh:mm:ss" on Linux or "[hh:]mm:ss.cc" on macOS.
     *
     * @param  string  $time
     * @return float|null
     */
    public static function parseCpuTime($time)
    {
        if (! preg_match('/^(?:(\d+)-)?(?:(\d+):)?(\d+):(\d+(?:[.,]\d+)?)$/', trim($time), $matches)) {
            return null;
        }

        return (int) $matches[1] * 86400 + (int) $matches[2] * 3600 + (int) $matches[3] * 60
            + (float) str_replace(',', '.', $matches[4]);
    }

    /**
     * Get the number of clock ticks per second the CPU times in /proc are counted in.
     *
     * @return int
     */
    protected function clockTicks()
    {
        if (function_exists('posix_sysconf') && defined('POSIX_SC_CLK_TCK')) {
            $ticks = (int) posix_sysconf(POSIX_SC_CLK_TCK);

            if ($ticks > 0) {
                return $ticks;
            }
        }

        return 100;
    }
}
