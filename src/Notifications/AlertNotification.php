<?php

namespace Laravel\Horizon\Notifications;

use Carbon\CarbonInterval;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Messages\NexmoMessage;
use Illuminate\Notifications\Messages\SlackMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Slack\BlockKit\Blocks\SectionBlock;
use Illuminate\Notifications\Slack\SlackMessage as ChannelIdSlackMessage;
use Illuminate\Support\Str;
use Laravel\Horizon\Alerts\Alert;
use Laravel\Horizon\Contracts\AlertNotification as AlertNotificationContract;
use Laravel\Horizon\Horizon;

class AlertNotification extends Notification implements AlertNotificationContract
{
    use Queueable;

    /**
     * The alert.
     *
     * @var \Laravel\Horizon\Alerts\Alert
     */
    public $alert;

    /**
     * The state of the alert: firing or resolved.
     *
     * @var string
     */
    public $state;

    /**
     * Indicates if this is a "Still firing" reminder.
     *
     * @var bool
     */
    public $repeat;

    /**
     * How long the alert has been firing, or how long it lasted once resolved, in seconds.
     *
     * @var int
     */
    public $seconds;

    /**
     * Indicates if this is a test alert.
     *
     * @var bool
     */
    public $test;

    /**
     * Create a new notification instance.
     *
     * @param  \Laravel\Horizon\Alerts\Alert  $alert
     * @param  string  $state
     * @param  bool  $repeat
     * @param  int  $seconds
     * @param  bool  $test
     * @return void
     */
    public function __construct(Alert $alert, $state = 'firing', $repeat = false, $seconds = 0, $test = false)
    {
        $this->alert = $alert;
        $this->state = $state;
        $this->repeat = (bool) $repeat;
        $this->seconds = (int) $seconds;
        $this->test = (bool) $test;
    }

    /**
     * Get the notification's delivery channels, which are the ones it was routed to.
     *
     * @param  mixed  $notifiable
     * @return array
     */
    public function via($notifiable)
    {
        return $notifiable instanceof AnonymousNotifiable ? array_keys($notifiable->routes) : [];
    }

    /**
     * Get the subject of the notification.
     *
     * @return string
     */
    public function subject()
    {
        $prefix = match (true) {
            $this->state === 'resolved' => 'Resolved: ',
            $this->repeat => 'Still firing: ',
            default => '',
        };

        return sprintf('[%s] %s%s: %s', $this->alert->severity, $prefix, config('horizon.name'), $this->alert->title);
    }

    /**
     * Get the mail representation of the notification.
     *
     * @param  mixed  $notifiable
     * @return \Illuminate\Notifications\Messages\MailMessage
     */
    public function toMail($notifiable)
    {
        $message = (new MailMessage)
            ->subject($this->subject())
            ->greeting($this->alert->title);

        if ($this->state === 'resolved') {
            $message->success();
        } elseif ($this->alert->severity === 'critical') {
            $message->error();
        }

        if ($this->test) {
            $message->line('This is a test alert sent from Horizon.');
        }

        $message->line($this->alert->summary)->line($this->durationLine());

        foreach ($this->contextLines() as $line) {
            $message->line($line);
        }

        if ($this->alert->url) {
            $message->action('Open Horizon', $this->alert->url);
        }

        return $message;
    }

    /**
     * Get the Slack representation of the notification.
     *
     * @param  mixed  $notifiable
     * @return \Illuminate\Notifications\Messages\SlackMessage
     */
    public function toSlack($notifiable)
    {
        $destination = $notifiable instanceof AnonymousNotifiable ? $notifiable->routeNotificationFor('slack') : Horizon::$slackWebhookUrl;
        $fromName = 'Laravel Horizon';
        $imageUrl = 'https://laravel.com/assets/img/horizon-48px.png';
        $content = $this->alert->summary.' '.$this->durationLine();

        if (class_exists('\Illuminate\Notifications\Slack\SlackMessage') &&
            class_exists('\Illuminate\Notifications\Slack\BlockKit\Blocks\SectionBlock') &&
            ! (is_string($destination) && Str::startsWith($destination, ['http://', 'https://']))) {
            return (new ChannelIdSlackMessage)
                ->username($fromName)
                ->image($imageUrl)
                ->text($this->subject())
                ->headerBlock(Str::limit($this->subject(), 140))
                ->sectionBlock(function (SectionBlock $block) use ($content): void { // @phpstan-ignore-line
                    $block->text($content);
                });
        }

        return (new SlackMessage) // @phpstan-ignore-line
            ->from($fromName)
            ->to(Horizon::$slackChannel)
            ->image($imageUrl)
            ->content($this->subject())
            ->attachment(function ($attachment) use ($content) {
                $attachment->title($this->alert->title, $this->alert->url)
                    ->content($content)
                    ->color($this->color())
                    ->fields(collect($this->context())->mapWithKeys(fn ($value, $key) => [Str::headline($key) => $value])->all());
            });
    }

    /**
     * Get the Nexmo / SMS representation of the notification.
     *
     * @param  mixed  $notifiable
     * @return \Illuminate\Notifications\Messages\NexmoMessage
     */
    public function toNexmo($notifiable)
    {
        return (new NexmoMessage)->content(Str::limit($this->subject().' - '.$this->alert->summary, 300)); // @phpstan-ignore-line
    }

    /**
     * Get the webhook representation of the notification.
     *
     * The alert key stays the same while the alert fires and once it resolved.
     *
     * @param  mixed  $notifiable
     * @return array
     */
    public function toWebhook($notifiable)
    {
        return [
            'application' => config('horizon.name'),
            'environment' => config('app.env'),
            'state' => $this->state,
            'repeat' => $this->repeat,
            'seconds' => $this->seconds,
            'alert' => array_merge($this->alert->toArray(), [
                'context' => (object) $this->alert->context,
            ]),
        ];
    }

    /**
     * Get the colour of the Slack attachment for the severity, or green once resolved.
     *
     * @return string
     */
    public function color()
    {
        if ($this->state === 'resolved') {
            return '#22c55e';
        }

        return match ($this->alert->severity) {
            'critical' => '#ef4444',
            'warning' => '#f59e0b',
            default => '#3b82f6',
        };
    }

    /**
     * Get the line that says how long the alert fired or lasted.
     *
     * @return string
     */
    protected function durationLine()
    {
        $duration = CarbonInterval::seconds(max($this->seconds, 1))->cascade()->forHumans(['parts' => 2]);

        if ($this->state === 'resolved') {
            return "Resolved after {$duration}.";
        }

        return $this->seconds > 0 ? "Firing for {$duration}." : 'Firing now.';
    }

    /**
     * Get the facts of the alert as lines.
     *
     * @return array<int, string>
     */
    protected function contextLines()
    {
        return collect($this->context())
            ->map(fn ($value, $key) => Str::headline($key).': '.$value)
            ->values()
            ->all();
    }

    /**
     * Get the facts of the alert that can be shown as text, lists joined by commas.
     *
     * @return array<string, string>
     */
    protected function context()
    {
        return collect($this->alert->context)
            ->map(fn ($value) => is_array($value) ? (array_is_list($value) && collect($value)->every(fn ($item) => is_scalar($item)) ? implode(', ', $value) : null) : $value)
            ->filter(fn ($value) => is_scalar($value) && $value !== '')
            ->map(fn ($value) => is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value)
            ->all();
    }
}
