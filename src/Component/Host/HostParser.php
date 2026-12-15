<?php

declare(strict_types=1);

namespace Rowbot\URL\Component\Host;

use ReflectionClass;
use ReflectionClassConstant;
use Rowbot\Idna\Idna;
use Rowbot\URL\ParserContext;
use Rowbot\URL\String\CodePoint;
use Rowbot\URL\String\EncodeSet;
use Rowbot\URL\String\PercentEncoder;
use Rowbot\URL\String\USVStringInterface;

use function array_filter;
use function assert;
use function mb_strcut;
use function mb_strlen;
use function preg_match;
use function rawurldecode;
use function str_starts_with;
use function strtr;

use const ARRAY_FILTER_USE_KEY;
use const PREG_OFFSET_CAPTURE;

/**
 * @see https://url.spec.whatwg.org/#concept-host-parser
 */
class HostParser
{
    /**
     * @see https://url.spec.whatwg.org/#forbidden-host-code-point
     * @see https://url.spec.whatwg.org/#forbidden-domain-code-point
     */
    private const FORBIDDEN_HOST_CODEPOINTS = '\x00\x09\x0A\x0D\x20#\/:<>?@[\\\\\]^|';
    private const FORBIDDEN_DOMAIN_CODEPOINTS = self::FORBIDDEN_HOST_CODEPOINTS . '\x01-\x1F%\x7F';
    private const NON_ASCII = '/[^\x00-\x7F]/';
    private const ASCII_UPPERCASE = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const ASCII_LOWERCASE = 'abcdefghijklmnopqrstuvwxyz';

    /**
     * Parses a host string. The string could represent a domain, IPv4 or IPv6 address, or an opaque host.
     *
     * @param bool $isOpaque (optional) Whether or not the URL has a special scheme.
     *
     * @return \Rowbot\URL\Component\Host\HostInterface|false The returned Host can never be a null host.
     */
    public function parse(
        ParserContext $context,
        USVStringInterface $input,
        bool $isOpaque = false
    ): HostInterface|false {
        if ($input->startsWith('[')) {
            if (!$input->endsWith(']')) {
                // Validation error.
                $context->logger?->warning('IPv6-unclosed', [
                    'input'  => (string) $context->input,
                    'column' => $context->iter->key() + 2,
                ]);

                return false;
            }

            return IPv6AddressParser::parse($context, $input->substr(1, -1));
        }

        if ($isOpaque) {
            return $this->parseOpaqueHost($context, $input);
        }

        assert(!$input->isEmpty());
        $domain = rawurldecode((string) $input);
        $beStrict = false;
        $asciiDomain = $this->domainToAscii($context, $domain, $beStrict);

        if ($asciiDomain === false) {
            return false;
        }

        $matches = [];

        if ($asciiDomain->matches('/[' . self::FORBIDDEN_DOMAIN_CODEPOINTS . ']/u', $matches, PREG_OFFSET_CAPTURE)) {
            // Validation error.
            $context->logger?->warning('domain-invalid-code-point', [
                'input'  => (string) $asciiDomain,
                'column' => mb_strlen(mb_strcut((string) $asciiDomain, 0, $matches[0][1], 'utf-8'), 'utf-8') + 1,
                'unicode_domain' => $this->domainToUnicode($context, (string) $asciiDomain, $beStrict, true),
            ]);

            return false;
        }

        if (IPv4AddressParser::endsInIPv4Number($asciiDomain)) {
            return IPv4AddressParser::parse($context, $asciiDomain);
        }

        return $asciiDomain;
    }

    /**
     * @see https://url.spec.whatwg.org/#concept-domain-to-ascii
     */
    private function domainToAscii(ParserContext $context, string $domain, bool $beStrict): StringHost|false
    {
        // 1. Let result be the result of running Unicode ToASCII with domain_name set to domain, UseSTD3ASCIIRules set
        // to beStrict, CheckHyphens set to beStrict, CheckBidi set to true, CheckJoiners set to true,
        // Transitional_Processing set to false, VerifyDnsLength set to beStrict, and IgnoreInvalidPunycode set to false.
        $idnResult = Idna::toAscii($domain, [
            'CheckHyphens'            => $beStrict,
            'CheckBidi'               => true,
            'CheckJoiners'            => true,
            'UseSTD3ASCIIRules'       => $beStrict,
            'Transitional_Processing' => false,
            'VerifyDnsLength'         => $beStrict,
            'IgnoreInvalidPunycode'   => false,
        ]);

        // 2. If result is a failure value, domain-to-ASCII validation error. This step does not return.
        if ($idnResult->hasErrors()) {
            // Validation error.
            $context->logger?->warning('domain-to-ASCII', [
                'input'        => $domain,
                'column_range' => [1, mb_strlen($domain, 'utf-8')],
                'idn_errors'   => $this->enumerateIdnaErrors($idnResult->getErrors()),
                'unicode_domain' => $this->domainToUnicode($context, $domain, $beStrict, true),
            ]);
        }

        if (!$beStrict && preg_match(self::NON_ASCII, $domain) !== 1) {
            // When beStrict is false and domain is an ASCII string, the result is domain lowercased regardless of the
            // outcome of Unicode ToASCII, due to web compatibility.
            $result = new StringHost(strtr($domain, self::ASCII_UPPERCASE, self::ASCII_LOWERCASE));
        } elseif ($idnResult->hasErrors()) {
            return false;
        } else {
            $result = new StringHost($idnResult->getDomain());
        }

        // 3. If beStrict is false:
        if (!$beStrict) {
            // 3.1. If result is the empty string, domain-to-ASCII validation error, return failure.
            if ($result->isEmpty()) {
                // Validation error.
                $context->logger?->warning('domain-to-ASCII', [
                    'input'        => $domain,
                    'column_range' => [1, mb_strlen($domain, 'utf-8')],
                    'idn_errors'   => $this->enumerateIdnaErrors($idnResult->getErrors()),
                    'unicode_domain' => $this->domainToUnicode($context, $domain, $beStrict, true),
                ]);

                return false;
            }

            $matches = [];

            // 3.2. If result contains a forbidden domain code point, domain-invalid-code-point validation error, return failure.
            if ($result->matches('/[' . self::FORBIDDEN_DOMAIN_CODEPOINTS . ']/u', $matches, PREG_OFFSET_CAPTURE)) {
                // Validation error.
                $context->logger?->warning('domain-invalid-code-point', [
                    'input'  => (string) $result,
                    'column' => mb_strlen(mb_strcut((string) $result, 0, $matches[0][1], 'utf-8'), 'utf-8') + 1,
                ]);

                return false;
            }
        }

        // 4. Assert: result is not the empty string and does not contain a forbidden domain code point.
        assert(!$result->isEmpty() && !$result->matches('/[' . self::FORBIDDEN_DOMAIN_CODEPOINTS . ']/u'));

        // 5. Return result.
        return $result;
    }

    /**
     * @see https://url.spec.whatwg.org/#concept-domain-to-unicode
     */
    private function domainToUnicode(
        ParserContext $context,
        string $domain,
        bool $beStrict,
        bool $suppressErrors = false
    ): string {
        // 1. Let result be the result of running Unicode ToUnicode with domain_name set to domain, CheckHyphens set to beStrict,
        // CheckBidi set to true, CheckJoiners set to true, UseSTD3ASCIIRules set to beStrict, Transitional_Processing set to false,
        // and IgnoreInvalidPunycode set to false.
        $result = Idna::toUnicode($domain, [
            'CheckHyphens'            => $beStrict,
            'CheckBidi'               => true,
            'CheckJoiners'            => true,
            'UseSTD3ASCIIRules'       => $beStrict,
            'Transitional_Processing' => false,
            'IgnoreInvalidPunycode'   => false,
        ]);

        // 2. Signify domain-to-Unicode validation errors for any returned errors, and then, return result.
        if (!$suppressErrors && $result->hasErrors()) {
            $context->logger?->warning('domain-to-Unicode', [
                'column_range' => [1, mb_strlen($domain, 'utf-8')],
                'idn_errors'   => $this->enumerateIdnaErrors($result->getErrors()),
                'unicode_domain' => $result->getDomain(),
            ]);
        }

        return $result->getDomain();
    }

    /**
     * Parses an opaque host.
     *
     * @see https://url.spec.whatwg.org/#concept-opaque-host-parser
     */
    private function parseOpaqueHost(ParserContext $context, USVStringInterface $input): HostInterface|false
    {
        $matches = [];

        if ($input->matches('/[' . self::FORBIDDEN_HOST_CODEPOINTS . ']/u', $matches, PREG_OFFSET_CAPTURE)) {
            // Validation error.
            $context->logger?->warning('host-invalid-code-point', [
                'input'  => (string) $input,
                'column' => mb_strlen(mb_strcut((string) $input, 0, $matches[0][1], 'utf-8'), 'utf-8') + 1,
            ]);

            return false;
        }

        foreach ($input as $i => $codePoint) {
            if ($codePoint !== '%' && !CodePoint::isUrlCodePoint($codePoint)) {
                // Validation error.
                $context->logger?->notice('invalid-URL-unit', [
                    'input'  => (string) $input,
                    'column' => $i,
                ]);
            } elseif ($codePoint === '%' && !$input->substr($i + 1)->startsWithTwoAsciiHexDigits()) {
                // Validation error.
                $context->logger?->notice('invalid-URL-unit', [
                    'input'  => (string) $input,
                    'column' => $i,
                ]);
            }
        }

        $percentEncoder = new PercentEncoder();
        $output = $percentEncoder->percentEncodeAfterEncoding('utf-8', (string) $input, EncodeSet::C0_CONTROL);

        return new StringHost($output);
    }

    /**
     * @return list<string>
     */
    private function enumerateIdnaErrors(int $bitmask): array
    {
        $reflection = new ReflectionClass(Idna::class);
        $errorConstants = array_filter(
            $reflection->getConstants(ReflectionClassConstant::IS_PUBLIC),
            static fn (string $name): bool => str_starts_with($name, 'ERROR_'),
            ARRAY_FILTER_USE_KEY
        );
        $errors = [];

        foreach ($errorConstants as $name => $value) {
            // @phpstan-ignore binaryOp.invalid
            if (($value & $bitmask) !== 0) {
                $errors[] = $name;
            }
        }

        return $errors;
    }
}
