<?php

declare(strict_types=1);

namespace Zeridion\Flare\Worker;

/**
 * A simple {@see Logger} that writes one line per record to STDERR (or any
 * stream you pass). Handy for the CLI worker and the starter sample; production
 * apps will usually adapt their own logger to the {@see Logger} contract.
 *
 * Records at or above a minimum level are emitted; everything below is dropped.
 * Structured context is appended as a compact JSON object so log scrapers can
 * pick out fields like `job_id`. Never logs an API key or a raw payload.
 */
final class StderrLogger implements Logger
{
    /** Severity ordering for the eight PSR-3-style levels (low → high). */
    private const LEVELS = [
        'debug'     => 0,
        'info'      => 1,
        'notice'    => 2,
        'warning'   => 3,
        'error'     => 4,
        'critical'  => 5,
        'alert'     => 6,
        'emergency' => 7,
    ];

    /** @var resource */
    private $stream;
    private int $minLevel;

    /**
     * @param resource|null $stream Defaults to STDERR.
     */
    public function __construct(string $minLevel = 'info', $stream = null)
    {
        $this->minLevel = self::LEVELS[$minLevel] ?? self::LEVELS['info'];
        $this->stream   = $stream ?? \STDERR;
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $weight = self::LEVELS[$level] ?? self::LEVELS['info'];
        if ($weight < $this->minLevel) {
            return;
        }

        $line = sprintf('[%s] %s', strtoupper($level), $message);
        if ($context !== []) {
            $line .= ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        fwrite($this->stream, $line . "\n");
    }
}
