<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/**
 * Parses consolidation results from LLM JSON or Markdown-wrapped JSON.
 */
final class ConsolidationResultParser
{
    /** The next code fence outside a JSON string: a fence inside a string is part of the wording. */
    private const string CLOSING_FENCE_PATTERN = '/"(?:[^"\\\\\r\n]++|\\\\.)*+"(*SKIP)(*FAIL)|```/s';

    /**
     * Parse the LLM output string or file content into an array.
     *
     * @param string $content
     * @return array<string, mixed>
     * @throws ValidationException
     */
    public function parse(string $content): array
    {
        $json = $this->jsonText(trim($content));

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ValidationException('', null, null, 'malformed JSON consolidation result: ' . $e->getMessage());
        }

        if (!is_array($decoded)) {
            throw new ValidationException('', null, null, 'consolidation result is not a JSON object');
        }
        $this->assertUniqueKeys($json);

        return $decoded;
    }

    /**
     * The reply itself when it is JSON, otherwise its first ```json block, otherwise its first block.
     */
    private function jsonText(string $content): string
    {
        if (json_validate($content)) {
            return $content;
        }

        $block = $this->block($content, '```');
        // A ```json inside a block that is JSON belongs to one of its strings. Only one after that block counts, and only
        // at the start of a line, because the string of a second block can contain one too.
        if ($block !== null && str_contains($block, '```json') && json_validate($block)) {
            $rest = explode($block, $content, 2)[1];
            if (preg_match('/^\h*`{3,}json/m', $rest, $later, PREG_OFFSET_CAPTURE) !== 1) {
                return $block;
            }

            return $this->block(substr($rest, $later[0][1]), '```json') ?? $block;
        }

        return $this->block($content, '```json') ?? $block ?? $content;
    }

    /**
     * What the first $opening fence wraps, or null when it is missing or never closed.
     */
    private function block(string $content, string $opening): ?string
    {
        $start = strpos($content, $opening);
        if ($start === false) {
            return null;
        }
        $start += strlen($opening);
        $start += strspn($content, '`', $start);
        if (preg_match(self::CLOSING_FENCE_PATTERN, $content, $closing, PREG_OFFSET_CAPTURE, $start) !== 1) {
            return null;
        }

        return substr($content, $start, $closing[0][1] - $start);
    }

    /**
     * json_decode() keeps the last of two equal keys, so a contradictory result would import as its second half.
     *
     * @param string $json valid JSON, so strings and brackets are all it takes to follow its objects
     */
    private function assertUniqueKeys(string $json): void
    {
        // Without escapes a string is one run of characters, so its length cannot exhaust PCRE. All offsets stay the same.
        $plain = preg_replace('/\\\\./s', '__', $json);
        if ($plain === null || preg_match_all('/[{}\[\]]|("[^"]*+")(\s*+:)?/', $plain, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            throw new ValidationException('', null, null, 'cannot check consolidation result for duplicate keys');
        }

        $keysByDepth = [];
        $depth = 0;
        foreach ($tokens as $token) {
            if ($token[0][0] === '{' || $token[0][0] === '[') {
                $keysByDepth[++$depth] = [];
            } elseif ($token[0][0] === '}' || $token[0][0] === ']') {
                --$depth;
            } elseif (isset($token[1], $token[2])) {
                $key = json_decode(substr($json, $token[1][1], strlen($token[1][0])), true, 512, JSON_THROW_ON_ERROR);
                if (isset($keysByDepth[$depth][$key])) {
                    throw new ValidationException('', null, null, 'duplicate key in consolidation result: ' . $key);
                }
                $keysByDepth[$depth][$key] = true;
            }
        }
    }
}
