<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tracing\HttpClient;

/**
 * Wraps {@see \JsonSerializable} values so the HTTP client invokes them once
 * while recording their serialized results for the tracing span.
 *
 * Lifecycle for a request's `json` option:
 *  1. Before sending, {@see wrap()} replaces any {@see \JsonSerializable} values
 *     in the payload with observer instances.
 *  2. During sending, Symfony's `json_encode()` invokes each observer's
 *     {@see jsonSerialize()}, which delegates once to the original object and
 *     stores the serialized output on the observer.
 *  3. After sending, {@see encode()} unwraps those recorded results and encodes
 *     them for the span without invoking any {@see \JsonSerializable} again.
 *
 * @internal
 */
final class JsonSerializationObserver implements \JsonSerializable
{
    private const MAX_DEPTH = 512;
    private const SYMFONY_JSON_FLAGS = \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_AMP | \JSON_HEX_QUOT | \JSON_PRESERVE_ZERO_FRACTION;

    /**
     * @var \JsonSerializable
     */
    private $value;

    /**
     * @var int
     */
    private $budget;

    /**
     * @var int
     */
    private $depth;

    /**
     * @var array<int, true>
     */
    private $ancestors;

    /**
     * @var bool
     */
    private $serialized = false;

    /**
     * @var bool
     */
    private $skipped = false;

    /**
     * @var mixed
     */
    private $result = null;

    /**
     * @param array<int, true> $ancestors
     */
    private function __construct(\JsonSerializable $value, int $budget, int $depth, array $ancestors)
    {
        $this->value = $value;
        $this->budget = $budget;
        $this->depth = $depth;
        $this->ancestors = $ancestors;
    }

    /**
     * Replaces {@see \JsonSerializable} values inside a non-null JSON option value with observers.
     * Returns null when the value exceeds the size/depth budget or contains a cycle.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    public static function wrap($value, int $maxBodyLength)
    {
        $remaining = self::elementBudget($maxBodyLength);
        $wrapped = false;
        $observed = self::wrapValue($value, $remaining, 0, [], $wrapped);

        return $remaining >= 0 ? $observed : null;
    }

    /**
     * Encodes a previously wrapped payload after the HTTP client has serialized it.
     * Returns null if any observer was not invoked, cannot be re-encoded safely, or exceeds the budget.
     *
     * @param mixed $payload
     */
    public static function encode($payload, int $maxBodyLength): ?string
    {
        $remaining = self::elementBudget($maxBodyLength);
        $unwrapped = self::unwrapValue($payload, $remaining, 0, []);
        if ($remaining < 0) {
            return null;
        }

        // Match Symfony's encoding for the size check before the SDK filters the body.
        $encoded = json_encode($unwrapped, self::SYMFONY_JSON_FLAGS);

        return false !== $encoded ? $encoded : null;
    }

    /**
     * @return mixed
     */
    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        $result = $this->value->jsonSerialize();

        // Reset state on each invocation so retries (e.g. RetryableHttpClient) record the latest result.
        $this->serialized = true;
        $this->skipped = false;
        $this->result = null;

        if ($result === $this->value) {
            if (self::hasInternalClass($result)) {
                // Leave internal-class encoding (e.g. ArrayObject, DateTime) to PHP so the request body is never altered.
                $this->skipped = true;

                return $result;
            }

            // PHP encodes public properties when a serializer returns itself.
            $result = (object) get_object_vars($result);
        }

        // Recursively wrap any nested JsonSerializable returned by jsonSerialize() so it is also captured once.
        $remaining = $this->budget;
        $wrapped = false;
        $observed = self::wrapValue($result, $remaining, $this->depth + 1, $this->ancestors, $wrapped);
        if ($remaining < 0) {
            $this->skipped = true;

            return $result;
        }

        $this->result = $observed;

        return $observed;
    }

    /**
     * @param mixed            $value
     * @param array<int, true> $ancestors
     *
     * @return mixed
     */
    private static function wrapValue($value, int &$remaining, int $depth, array $ancestors, bool &$wrapped)
    {
        if ($remaining < 0 || $depth >= self::MAX_DEPTH) {
            $remaining = -1;

            return $value;
        }

        if ($value instanceof \JsonSerializable) {
            if (!self::enterObject($value, $ancestors)) {
                $remaining = -1;

                return $value;
            }

            $wrapped = true;

            return new self($value, $remaining, $depth, $ancestors);
        }

        // Only descend into arrays and plain stdClass objects; other objects (e.g. DTOs) are left untouched
        // so we never mutate caller-owned instances.
        if (\is_array($value)) {
            return self::wrapEntries($value, $remaining, $depth, $ancestors, $wrapped);
        }

        if (self::isStdClass($value)) {
            if (!self::enterObject($value, $ancestors)) {
                $remaining = -1;

                return $value;
            }

            $stdClassWrapped = false;
            $observed = self::wrapEntries(get_object_vars($value), $remaining, $depth, $ancestors, $stdClassWrapped);
            if ($remaining >= 0 && $stdClassWrapped) {
                $wrapped = true;

                return (object) $observed;
            }
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $entries
     * @param array<int, true>        $ancestors
     *
     * @return array<array-key, mixed>
     */
    private static function wrapEntries(array $entries, int &$remaining, int $depth, array $ancestors, bool &$wrapped): array
    {
        $remaining -= \count($entries);
        if ($remaining < 0) {
            return $entries;
        }

        $replacements = [];
        foreach ($entries as $key => $item) {
            if (!self::shouldObserve($item)) {
                continue;
            }

            $itemWrapped = false;
            $observed = self::wrapValue($item, $remaining, $depth + 1, $ancestors, $itemWrapped);
            if ($remaining < 0) {
                return $entries;
            }

            if ($itemWrapped) {
                $wrapped = true;
                $replacements[$key] = $observed;
            }
        }

        // Avoid copying when nothing inside needed wrapping.
        if (!$replacements) {
            return $entries;
        }

        return array_replace($entries, $replacements);
    }

    /**
     * Unwraps recorded observer results and rejects values that cannot be safely re-encoded.
     *
     * @param mixed            $value
     * @param array<int, true> $ancestors
     *
     * @return mixed
     */
    private static function unwrapValue($value, int &$remaining, int $depth, array $ancestors)
    {
        if ($remaining < 0 || $depth >= self::MAX_DEPTH) {
            $remaining = -1;

            return null;
        }

        if ($value instanceof self) {
            // Bail out if the HTTP client never serialized this observer (e.g. mock/custom client)
            // or if capturing its result was skipped due to budget/internal-class handling.
            if (!$value->serialized || $value->skipped) {
                $remaining = -1;

                return null;
            }

            return self::unwrapValue($value->result, $remaining, $depth + 1, $ancestors);
        }

        if (\is_scalar($value) || null === $value) {
            return $value;
        }

        if (\is_array($value)) {
            return self::unwrapEntries($value, $remaining, $depth, $ancestors);
        }

        // Never allow an unwrapped JsonSerializable into json_encode() for the span,
        // otherwise its jsonSerialize() would run a second time (e.g. inside a plain DTO property).
        if (!\is_object($value) || $value instanceof \JsonSerializable) {
            $remaining = -1;

            return null;
        }

        if (self::isSafeLeafObject($value)) {
            return $value;
        }

        // Reject other internal classes (e.g. ArrayObject) because their JSON properties may contain
        // JsonSerializable items not visible via get_object_vars().
        if ((!self::isStdClass($value) && self::hasInternalClass($value)) || !self::enterObject($value, $ancestors)) {
            $remaining = -1;

            return null;
        }

        // Validate every public property (and unwrap any nested observers inside stdClass).
        $unwrapped = self::unwrapEntries(get_object_vars($value), $remaining, $depth, $ancestors);
        if (null === $unwrapped) {
            return null;
        }

        return self::isStdClass($value) ? (object) $unwrapped : $value;
    }

    /**
     * @param array<array-key, mixed> $entries
     * @param array<int, true>        $ancestors
     *
     * @return array<array-key, mixed>|null
     */
    private static function unwrapEntries(array $entries, int &$remaining, int $depth, array $ancestors): ?array
    {
        $remaining -= \count($entries);
        if ($remaining < 0) {
            return null;
        }

        foreach ($entries as $key => $item) {
            $entries[$key] = self::unwrapValue($item, $remaining, $depth + 1, $ancestors);
            if ($remaining < 0) {
                return null;
            }
        }

        return $entries;
    }

    /**
     * Every JSON array or object entry takes at least 2 bytes, so more than floor(limit / 2) entries cannot fit.
     */
    private static function elementBudget(int $maxBodyLength): int
    {
        return intdiv($maxBodyLength, 2);
    }

    /**
     * Marks an object as active along the current recursion path, returning false if a cycle is detected.
     *
     * @param array<int, true> $ancestors
     */
    private static function enterObject(object $object, array &$ancestors): bool
    {
        $id = spl_object_id($object);
        if (isset($ancestors[$id])) {
            return false;
        }

        $ancestors[$id] = true;

        return true;
    }

    /**
     * @param mixed $value
     */
    private static function shouldObserve($value): bool
    {
        return \is_array($value) || $value instanceof \JsonSerializable || self::isStdClass($value);
    }

    /**
     * @param mixed $value
     *
     * @phpstan-assert-if-true \stdClass $value
     */
    private static function isStdClass($value): bool
    {
        return $value instanceof \stdClass && \stdClass::class === \get_class($value);
    }

    /**
     * Checks whether an object encodes purely from internal scalar state with no nested values.
     */
    private static function isSafeLeafObject(object $object): bool
    {
        // Use is_a() with a string name to stay compatible with PHP 7.2-8.0 and Psalm targeting 8.0.
        if (is_a($object, 'BackedEnum')) {
            return true;
        }

        $class = \get_class($object);

        return \DateTime::class === $class || \DateTimeImmutable::class === $class;
    }

    private static function hasInternalClass(object $object): bool
    {
        for ($class = new \ReflectionObject($object); false !== $class; $class = $class->getParentClass()) {
            if ($class->isInternal() && \stdClass::class !== $class->getName()) {
                return true;
            }
        }

        return false;
    }
}
