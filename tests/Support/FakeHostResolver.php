<?php

namespace Tests\Support;

use App\Helpers\HostResolver;

/**
 * DNS stand-in for PublicHost: answers from a fixed table and never touches the network.
 *
 * A host maps to a list of addresses, or to a list of such lists to answer differently on each
 * lookup (the last answer repeats), which simulates a DNS record that changes between two lookups.
 */
class FakeHostResolver implements HostResolver
{
    /** @var string[] hosts looked up, in order */
    public array $lookups = [];

    private array $calls = [];

    public function __construct(private array $answers = [])
    {
    }

    public function resolve(string $host): array
    {
        $this->lookups[] = $host;
        // '*' answers every host without an entry of its own.
        $answer = $this->answers[$host] ?? $this->answers['*'] ?? [];

        if ($answer !== [] && is_array($answer[0])) {
            $call = $this->calls[$host] = ($this->calls[$host] ?? -1) + 1;

            return $answer[min($call, count($answer) - 1)];
        }

        return $answer;
    }
}
