<?php

namespace Laravel\Horizon\Tests\Unit;

use Laravel\Horizon\ProcessResources;
use PHPUnit\Framework\TestCase;

class ProcessResourcesTest extends TestCase
{
    public function test_resident_memory_is_read_from_proc_status()
    {
        $status = implode("\n", [
            'Name:	php',
            'State:	S (sleeping)',
            'Pid:	4242',
            'VmPeak:	  312400 kB',
            'VmRSS:	   65536 kB',
            'RssAnon:	   40000 kB',
        ]);

        $this->assertSame(65536 * 1024, ProcessResources::parseProcStatus($status));
        $this->assertNull(ProcessResources::parseProcStatus("Name:\tkthreadd\nState:\tS (sleeping)"));
    }

    public function test_cpu_time_is_read_from_proc_stat()
    {
        // The command name may hold spaces and parentheses, so fields are counted after the last ")"...
        $stat = '4242 (php (artisan) x) S 4200 4242 4200 0 -1 4194560 52000 0 0 0 1234 266 0 0 20 0 1 0 900000 330000000 16384 18446744073709551615 0 0 0 0 0 0 0 4096 0 0 0 17 3 0 0 0 0 0';

        $this->assertSame(15.0, ProcessResources::parseProcStat($stat, 100));
        $this->assertSame(1.5, ProcessResources::parseProcStat($stat, 1000));
        $this->assertNull(ProcessResources::parseProcStat('4242 (php) S 1 2', 100));
    }

    public function test_memory_and_cpu_time_are_read_from_ps_output()
    {
        // Linux shows "[dd-]hh:mm:ss", macOS "[hh:]mm:ss.cc"...
        $output = implode("\n", [
            ' 4242  65536 00:01:02',
            ' 4243 131072 1-02:03:04',
            ' 4244   2048   0:00.25',
            ' 4245   4096 123:45,50',
            'garbage line',
        ]);

        $this->assertSame([
            4242 => ['memory' => 65536 * 1024, 'cpu' => 62.0],
            4243 => ['memory' => 131072 * 1024, 'cpu' => 93784.0],
            4244 => ['memory' => 2048 * 1024, 'cpu' => 0.25],
            4245 => ['memory' => 4096 * 1024, 'cpu' => 7425.5],
        ], ProcessResources::parsePs($output));
    }

    public function test_the_resources_of_a_running_process_can_be_read()
    {
        $usage = (new ProcessResources)->get([getmypid(), 0, -5]);

        $this->assertSame([getmypid()], array_keys($usage));
        $this->assertGreaterThan(memory_get_usage() / 2, $usage[getmypid()]['memory']);
        $this->assertGreaterThan(0, $usage[getmypid()]['cpu']);
    }

    public function test_processes_that_are_gone_are_left_out()
    {
        $this->assertSame([], (new ProcessResources)->get([99999999]));
        $this->assertSame([], (new ProcessResources)->get([]));
    }
}
