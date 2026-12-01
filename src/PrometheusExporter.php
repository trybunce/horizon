<?php

namespace Laravel\Horizon;

use Laravel\Horizon\Contracts\ExportsMeasurements;

class PrometheusExporter implements ExportsMeasurements
{
    /**
     * Get the current measurements of Horizon in the Prometheus text format.
     *
     * @return string
     */
    public function export()
    {
        $started = hrtime(true);

        $families = [
            $this->gauge('info', 'Information about this Horizon installation, always 1.', [
                [['name' => (string) config('horizon.name')], 1],
            ]),
        ];

        $families[] = $this->gauge('scrape_duration_seconds', 'Seconds it took to gather these metrics.', [
            [[], round((hrtime(true) - $started) / 1e9, 6)],
        ]);

        return $this->render($families);
    }

    /**
     * Get the content type of the Prometheus text format.
     *
     * @return string
     */
    public function contentType()
    {
        return 'text/plain; version=0.0.4; charset=utf-8';
    }

    /**
     * Create a counter metric family.
     *
     * @param  string  $name
     * @param  string  $help
     * @param  array<int, array{0: array<string, string>, 1: int|float|bool}>  $samples
     * @return array{name: string, type: string, help: string, samples: array}
     */
    protected function counter($name, $help, array $samples)
    {
        return $this->family('counter', $name, $help, $samples);
    }

    /**
     * Create a gauge metric family.
     *
     * @param  string  $name
     * @param  string  $help
     * @param  array<int, array{0: array<string, string>, 1: int|float|bool}>  $samples
     * @return array{name: string, type: string, help: string, samples: array}
     */
    protected function gauge($name, $help, array $samples)
    {
        return $this->family('gauge', $name, $help, $samples);
    }

    /**
     * Create a metric family with the configured prefix.
     *
     * @param  string  $type
     * @param  string  $name
     * @param  string  $help
     * @param  array<int, array{0: array<string, string>, 1: int|float|bool}>  $samples
     * @return array{name: string, type: string, help: string, samples: array}
     */
    protected function family($type, $name, $help, array $samples)
    {
        $prefix = preg_replace('/[^a-zA-Z0-9_:]/', '_', (string) config('horizon.prometheus.prefix', 'horizon'));

        return [
            'name' => $prefix === '' ? $name : $prefix.'_'.$name,
            'type' => $type,
            'help' => $help,
            'samples' => $samples,
        ];
    }

    /**
     * Render the given metric families in the Prometheus text format (version 0.0.4).
     *
     * Families without samples are left out.
     *
     * @param  array<int, array{name: string, type: string, help: string, samples: array}>  $families
     * @return string
     */
    protected function render(array $families)
    {
        $lines = [];

        foreach ($families as $family) {
            if (empty($family['samples'])) {
                continue;
            }

            $lines[] = '# HELP '.$family['name'].' '.strtr($family['help'], ['\\' => '\\\\', "\n" => '\\n']);
            $lines[] = '# TYPE '.$family['name'].' '.$family['type'];

            foreach ($family['samples'] as [$labels, $value]) {
                $lines[] = $family['name'].$this->labels($labels).' '.$this->value($value);
            }
        }

        return empty($lines) ? '' : implode("\n", $lines)."\n";
    }

    /**
     * Render the given labels, escaping backslashes, double quotes and line feeds in their values.
     *
     * @param  array<string, string>  $labels
     * @return string
     */
    protected function labels(array $labels)
    {
        if (empty($labels)) {
            return '';
        }

        return '{'.collect($labels)->map(fn ($value, $name) => $name.'="'.strtr((string) $value, [
            '\\' => '\\\\', '"' => '\\"', "\n" => '\\n',
        ]).'"')->implode(',').'}';
    }

    /**
     * Render the given sample value.
     *
     * @param  int|float|bool  $value
     * @return string
     */
    protected function value($value)
    {
        if (is_bool($value) || is_int($value)) {
            return (string) (int) $value;
        }

        return match (true) {
            is_nan($value) => 'NaN',
            is_infinite($value) => $value > 0 ? '+Inf' : '-Inf',
            floor($value) === $value && abs($value) < 1e15 => (string) (int) $value,
            default => sprintf('%.15g', $value),
        };
    }
}
