<?php

namespace Laravel\Horizon\Alerts;

class Alert
{
    /**
     * The severities an alert may have, most severe first.
     *
     * @var array<int, string>
     */
    const SEVERITIES = ['critical', 'warning', 'info'];

    /**
     * The key of the alert, stable for as long as the same condition fires.
     *
     * @var string
     */
    public $key;

    /**
     * The slug of the check that reported the alert.
     *
     * @var string
     */
    public $check;

    /**
     * The severity of the alert: critical, warning or info.
     *
     * @var string
     */
    public $severity;

    /**
     * The short title of the alert.
     *
     * @var string
     */
    public $title;

    /**
     * The sentence or two explaining the alert.
     *
     * @var string
     */
    public $summary;

    /**
     * The facts behind the alert, such as the queue and the wait.
     *
     * @var array
     */
    public $context;

    /**
     * The URL of the dashboard page that shows the problem.
     *
     * @var string|null
     */
    public $url;

    /**
     * Create a new alert instance.
     *
     * @param  string  $key
     * @param  string  $check
     * @param  string  $severity
     * @param  string  $title
     * @param  string  $summary
     * @param  array  $context
     * @param  string|null  $url
     * @return void
     */
    public function __construct($key, $check, $severity, $title, $summary, array $context = [], $url = null)
    {
        $this->key = (string) $key;
        $this->check = (string) $check;
        $this->severity = in_array($severity, static::SEVERITIES, true) ? $severity : 'warning';
        $this->title = (string) $title;
        $this->summary = (string) $summary;
        $this->context = $context;
        $this->url = $url;
    }

    /**
     * Create an alert from its array form.
     *
     * @param  array  $alert
     * @return static
     */
    public static function fromArray(array $alert)
    {
        return new static(
            $alert['key'] ?? '', $alert['check'] ?? '', $alert['severity'] ?? 'warning', $alert['title'] ?? '',
            $alert['summary'] ?? '', (array) ($alert['context'] ?? []), $alert['url'] ?? null
        );
    }

    /**
     * Get the array form of the alert.
     *
     * @return array{key: string, check: string, severity: string, title: string, summary: string, context: array, url: string|null}
     */
    public function toArray()
    {
        return [
            'key' => $this->key,
            'check' => $this->check,
            'severity' => $this->severity,
            'title' => $this->title,
            'summary' => $this->summary,
            'context' => $this->context,
            'url' => $this->url,
        ];
    }
}
