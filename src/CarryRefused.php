<?php

declare(strict_types=1);

namespace Aamio;

/**
 * An envelope, a frame or a write refused under aamio-carry-v1, with the code
 * the specification gives for it (docs/aamio-tillegg-kontrakt-3-2026-11-15.md
 * in the service repository).
 */
final class CarryRefused extends \RuntimeException
{
    /**
     * What was read of the envelope when it was refused after its sender was verified, so the carrier can say who it
     * came from (A7); null for a refusal before that.
     *
     * @var array<string, mixed>|null
     */
    public ?array $reading = null;

    /**
     * A bound message in a session no candidate has a challenge for (A9 point 8): who the hint may be and what the frame
     * said, though its signature could not be checked. null otherwise.
     *
     * @var array{mode: int, kind: int, session: string, counter: int, candidates: list<string>}|null
     */
    public ?array $unplaced = null;

    /**
     * The receipts of kind 3 or 4 that go back for the refusal, [partner pk, envelope], in the order they were made (A7.1).
     *
     * @var list<array{0: string, 1: string}>
     */
    public array $answers = [];

    public function __construct(public readonly string $carryCode, string $detail = '')
    {
        parent::__construct($carryCode . ($detail === '' ? '' : ': ' . $detail));
    }
}
