<?php

namespace Laravel\Horizon;

use Throwable;

class FailureFingerprint
{
    /**
     * The number of characters of a message that are normalized and hashed.
     *
     * @var int
     */
    const MESSAGE_LENGTH = 2000;

    /**
     * The patterns replacing the variable parts of a message, applied in order.
     *
     * @var array<string, string>
     */
    public static $normalizers = [
        // URLs go first, so their hosts, paths and numbers are not replaced on their own...
        '~\b[a-z][a-z0-9+.\-]*://[^\s\'"<>()\[\]{}]+~i' => '{url}',
        '/\b[a-z0-9._%+\-]+@[a-z0-9\-]+(?:\.[a-z0-9\-]+)*\.[a-z]{2,}\b/i' => '{email}',
        // Paths go before the IDs they may hold, such as a release directory...
        '#(?<![\w/.:~-])(?:~|\.\.?)?(?:/[\w.@+-]+){2,}/?#' => '{path}',
        '#\b[a-z]:\\\\(?:[^\\\\\s"\'<>|:*?]+\\\\)*[^\\\\\s"\'<>|:*?]+#i' => '{path}',
        '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i' => '{uuid}',
        '/(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?::\d{1,5})?(?![\w.])/' => '{ip}',
        // IPv6 addresses have a digit and either "::" or at least three colons, unlike "Model::find"...
        '/(?<![\w:])(?=[0-9a-f:]*\d)(?:(?:[0-9a-f]{1,4}:){3,7}[0-9a-f]{1,4}|(?=[0-9a-f:]*::)[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7})(?![\w:])/i' => '{ip}',
        '/\b0x[0-9a-f]+\b/i' => '{hex}',
        // Hex strings have a digit and a letter, so plain words and numbers are left alone...
        '/\b(?=[0-9a-f]*\d)(?=[0-9a-f]*[a-f])[0-9a-f]{8,}\b/i' => '{hex}',
        '/"(?:[^"\\\\]|\\\\.)*"/' => '"{str}"',
        // A single quote inside a word is an apostrophe, as in "can't"...
        '/(?<!\w)\'(?:[^\'\\\\]|\\\\.)*\'(?!\w)/' => '\'{str}\'',
        // Numbers inside words, as in "utf8mb4" or "sha1", are part of the word...
        '/(?<![a-z\d])\d+(?:\.\d+)?(?![a-z\d])/i' => '{n}',
    ];

    /**
     * The fingerprint, the SHA-1 hash of the parts below.
     *
     * @var string
     */
    public $hash;

    /**
     * The display name of the job that failed.
     *
     * @var string
     */
    public $job;

    /**
     * The class of the exception.
     *
     * @var string
     */
    public $exception;

    /**
     * The message of the exception, as thrown.
     *
     * @var string
     */
    public $message;

    /**
     * The message of the exception, with its variable parts replaced.
     *
     * @var string
     */
    public $normalized;

    /**
     * The first stack frame outside of vendor/, as "path:line", or an empty string.
     *
     * @var string
     */
    public $frame;

    /**
     * Create a new fingerprint instance.
     *
     * @param  string|null  $job
     * @param  string  $exception
     * @param  string|null  $message
     * @param  string  $frame
     * @return void
     */
    public function __construct($job, $exception, $message, $frame)
    {
        $this->job = (string) $job;
        $this->exception = $exception;
        $this->message = (string) $message;
        $this->normalized = static::normalize($this->message);
        $this->frame = $frame;

        $this->hash = sha1(implode('|', [$this->job, $this->exception, $this->normalized, $this->frame]));
    }

    /**
     * Create the fingerprint of the given exception thrown by the given job.
     *
     * @param  string|null  $job
     * @param  \Throwable  $exception
     * @return static
     */
    public static function for($job, Throwable $exception)
    {
        return new static($job, get_class($exception), $exception->getMessage(), static::frame($exception));
    }

    /**
     * Replace the variable parts of the given message, such as IDs, so similar failures match.
     *
     * The configured normalizers run after the built-in ones. An invalid pattern is skipped.
     *
     * @param  string  $message
     * @return string
     */
    public static function normalize($message)
    {
        $message = mb_substr((string) $message, 0, static::MESSAGE_LENGTH);

        $normalizers = array_merge(static::$normalizers, (array) config('horizon.failure_groups.normalizers', []));

        foreach ($normalizers as $pattern => $replacement) {
            $message = @preg_replace((string) $pattern, (string) $replacement, $message) ?? $message;
        }

        return trim($message);
    }

    /**
     * Determine if the given value has the format of a fingerprint, 40 lowercase hexadecimal characters.
     *
     * @param  mixed  $fingerprint
     * @return bool
     */
    public static function isValid($fingerprint)
    {
        return is_string($fingerprint) && preg_match('/^[0-9a-f]{40}$/', $fingerprint) === 1;
    }

    /**
     * Get the first frame of the given exception outside of vendor/, relative to the application.
     *
     * @param  \Throwable  $exception
     * @return string
     */
    public static function frame(Throwable $exception)
    {
        $frames = array_merge(
            [['file' => $exception->getFile(), 'line' => $exception->getLine()]],
            $exception->getTrace()
        );

        foreach ($frames as $frame) {
            if (! is_string($frame['file'] ?? null) || $frame['file'] === '') {
                continue;
            }

            $path = static::relativePath($frame['file']);

            if (! str_starts_with($path, 'vendor/') && ! str_contains($path, '/vendor/')) {
                return $path.':'.($frame['line'] ?? 0);
            }
        }

        return '';
    }

    /**
     * Get the given path relative to the application's base path, with forward slashes.
     *
     * @param  string  $path
     * @return string
     */
    protected static function relativePath($path)
    {
        $path = str_replace('\\', '/', $path);

        $base = rtrim(str_replace('\\', '/', base_path()), '/').'/';

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }
}
