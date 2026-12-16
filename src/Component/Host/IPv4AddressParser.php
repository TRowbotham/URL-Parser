<?php

declare(strict_types=1);

namespace Rowbot\URL\Component\Host;

use Psr\Log\LogLevel;
use Rowbot\URL\Component\Host\Math\NumberFactory;
use Rowbot\URL\ParserContext;
use Rowbot\URL\String\CodePoint;
use Rowbot\URL\String\StringListInterface;
use Rowbot\URL\String\USVStringInterface;

use function array_pop;
use function array_reduce;
use function array_slice;
use function assert;
use function count;
use function strlen;
use function strspn;

/**
 * @see https://url.spec.whatwg.org/#concept-ipv4-parser
 */
class IPv4AddressParser
{
    public static function parse(ParserContext $context, USVStringInterface $input): IPv4Address|false
    {
        // 1. Let parts be the result of strictly splitting input on U+002E (.).
        $parts = $input->split('.');
        $count = $parts->count();

        // 2. If the last item in parts is the empty string, then:
        if ($parts->last()->isEmpty()) {
            // 2.1. Validation error.
            $context->logger?->notice('IPv4-part-empty', [
                'input'  => (string) $input,
                'column' => $input->length() + 1,
            ]);

            // 2.2. If parts’s size is greater than 1, then remove the last item from parts.
            if ($count > 1) {
                $parts->pop();
                --$count;
            }
        }

        if ($count < 4) {
            $context->logger?->notice('IPv4-too-few-parts', [
                'input'  => (string) $input,
                'column' => array_reduce(
                    array_slice([...$parts], 0, $count),
                    static fn (int $carry, USVStringInterface $part): int => $carry + $part->length(),
                    $count
                ),
            ]);
        }

        // 3. If parts’s size is greater than 4, validation error, return failure.
        if ($count > 4) {
            $context->logger?->warning('IPv4-too-many-parts', [
                'input'  => (string) $input,
                'column' => array_reduce(
                    array_slice([...$parts], 0, 4),
                    static fn (int $carry, USVStringInterface $part): int => $carry + $part->length(),
                    4
                ),
            ]);

            return false;
        }

        // 4. Let numbers be an empty list.
        $numbers = [];

        // 5. For each part of parts:
        foreach ($parts as $i => $part) {
            // 5.1. Let result be the result of parsing part.
            $result = self::parseIPv4Number($part);

            // 5.2. If result is failure, validation error, return failure.
            if ($result === false) {
                $context->logger?->warning('IPv4-non-numeric-part', [
                    'input'        => (string) $input,
                    'column_range' => self::getColumnRange($i, $parts),
                ]);

                return false;
            }

            // 5.3. If result[1] is true, then set validationError to true.
            if ($result[1] === true) {
                // Validation error.
                $context->logger?->notice('IPv4-non-decimal-part', [
                    'input'        => (string) $input,
                    'column_range' => self::getColumnRange($i, $parts),
                ]);
            }

            // 5.4. Append result[0] to numbers.
            $numbers[] = $result[0];
        }

        $size = count($numbers);
        $sizeMinusOne = $size - 1;
        $failure = false;
        $errorQueue = [];

        // 6. If any item in numbers is greater than 255, validation error.
        foreach ($numbers as $i => $number) {
            if ($number->isGreaterThan(255)) {
                // 7. If any but the last item in numbers is greater than 255, then return failure.
                if ($i < $sizeMinusOne) {
                    $errorQueue[$i] = LogLevel::WARNING;
                    $failure = true;

                    break;
                }

                $errorQueue[$i] = LogLevel::NOTICE;

                break;
            }
        }

        $diff = 5 - $size;
        assert($diff > -1);
        $limit = NumberFactory::createNumber(256, 10)->pow($diff);

        // 8. If the last item in numbers is greater than or equal to 256 ** (5 − numbers’s size), validation error,
        // return failure.
        if ($numbers[$sizeMinusOne]->isGreaterThanOrEqualTo($limit)) {
            $errorQueue[$sizeMinusOne] = LogLevel::WARNING;
            $failure = true;
        }

        if ($context->logger !== null) {
            foreach ($errorQueue as $partIndex => $level) {
                $context->logger->log($level, 'IPv4-out-of-range-part', [
                    'input'        => (string) $input,
                    'column_range' => self::getColumnRange($partIndex, $parts),
                ]);
            }
        }

        if ($failure) {
            return false;
        }

        /**
         * 9. Let ipv4 be the last item in numbers.
         * 10. Remove the last item from numbers.
         *
         * @var \Rowbot\URL\Component\Host\Math\NumberInterface $ipv4
         */
        $ipv4 = array_pop($numbers);

        // 11. Let counter be 0.
        $counter = 0;

        // 12. For each n of numbers:
        foreach ($numbers as $number) {
            // 12.1. Increment ipv4 by n × 256 ** (3 − counter).
            $ipv4 = $ipv4->plus($number->multipliedBy(256 ** (3 - $counter)));

            // 12.2. Increment counter by 1.
            ++$counter;
        }

        // 13. Return ipv4.
        return new IPv4Address((string) $ipv4);
    }

    public static function endsInIPv4Number(USVStringInterface $input): bool
    {
        // 1. Assert: input is not the empty string.
        assert(!$input->isEmpty());

        // 2. Let parts be the result of strictly splitting input on U+002E (.).
        $parts = $input->split('.');

        // 3. If the last item in parts is the empty string, then remove the last item from parts.
        if ($parts->last()->isEmpty()) {
            $parts->pop();
        }

        // 4. Let last be the last item in parts.
        $last = $parts->last();

        // 5. If last is not the empty string and contains only ASCII digits, then return true.
        if (!$last->isEmpty() && strspn((string) $last, CodePoint::ASCII_DIGIT_MASK) === $last->length()) {
            return true;
        }

        // 6. If parsing last as an IPv4 number does not return failure, then return true.
        // 7. Return false.
        return self::parseIPv4Number($last) !== false;
    }

    /**
     * @see https://url.spec.whatwg.org/#ipv4-number-parser
     *
     * @return array{0: \Rowbot\URL\Component\Host\Math\NumberInterface, 1: bool}|false
     */
    private static function parseIPv4Number(USVStringInterface $input): array|false
    {
        // 1. If input is the empty string, then return failure.
        if ($input->isEmpty()) {
            return false;
        }

        // 2. Let validationError be false.
        $validationError = false;

        // 3. Let R be 10.
        $radix = 10;

        if ($input->length() > 1) {
            // 4. If input contains at least two code points and the first two code points are either "0x" or "0X",
            // then:
            if ($input->startsWith('0x') || $input->startsWith('0X')) {
                // 4.1. Set validationError to true.
                $validationError = true;

                // 4.2. Remove the first two code points from input.
                $input = $input->substr(2);

                // 4.3. Set R to 16.
                $radix = 16;

            // 5. Otherwise, if input contains at least two code points and the first code point is U+0030 (0), then:
            } elseif ($input->startsWith('0')) {
                // 5.1. Set validationError to true.
                $validationError = true;

                // 5.2. Remove the first code point from input.
                $input = $input->substr(1);

                // 5.3. Set R to 8.
                $radix = 8;
            }
        }

        // 6. If input is the empty string, then return 0.
        if ($input->isEmpty()) {
            return [NumberFactory::createNumber(0, 10), $validationError];
        }

        $s = (string) $input;
        $length = strlen($s);

        // 7. If input contains a code point that is not a radix-R digit, then return failure.
        if (
            ($radix === 10 && strspn($s, CodePoint::ASCII_DIGIT_MASK) !== $length)
            || ($radix === 16 && strspn($s, CodePoint::HEX_DIGIT_MASK) !== $length)
            || ($radix === 8 && strspn($s, CodePoint::OCTAL_DIGIT_MASK) !== $length)
        ) {
            return false;
        }

        assert($length !== 0);

        // 8. Let output be the mathematical integer value that is represented by input in radix-R notation, using ASCII
        // hex digits for digits with values 0 through 15.
        // 9. Return (output, validationError).
        return [NumberFactory::createNumber($s, $radix), $validationError];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function getColumnRange(int $i, StringListInterface $parts): array
    {
        $partsArray = [...$parts];
        $offset = $i;

        for ($j = 0; $j < $i; ++$j) {
            $offset += $partsArray[$j]->length();
        }

        $targetPartLength = $partsArray[$i]->length();

        return [$offset + 1, $offset + $partsArray[$i]->length() + ($targetPartLength > 0 ? 0 : 1)];
    }
}
