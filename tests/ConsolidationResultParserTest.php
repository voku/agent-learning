<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use voku\AgentLearning\ConsolidationResultParser;
use voku\AgentLearning\ValidationException;

final class ConsolidationResultParserTest extends TestCase
{
    public function testParsesRawJsonAndMarkdownFencedJson(): void
    {
        $parser = new ConsolidationResultParser();

        $rawJson = '{"action": "ADD", "source_findings": ["f-1"]}';
        $res1 = $parser->parse($rawJson);
        self::assertSame('ADD', $res1['action']);

        $fencedJson = "```json\n{\"action\": \"REPLACE\", \"source_findings\": [\"f-2\"]}\n```";
        $res2 = $parser->parse($fencedJson);
        self::assertSame('REPLACE', $res2['action']);
    }

    public function testThrowsOnMalformedJson(): void
    {
        $parser = new ConsolidationResultParser();
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('malformed JSON consolidation result');
        $parser->parse('{"action": "ADD", invalid_json}');
    }

    /** @return iterable<string, array{string}> */
    public static function repliesAroundAResultWithCodeFences(): iterable
    {
        $compact = json_encode(self::resultWithCodeFences(), JSON_THROW_ON_ERROR);
        $pretty = json_encode(self::resultWithCodeFences(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        foreach (['compact' => $compact, 'pretty-printed' => $pretty] as $shape => $json) {
            yield $shape . ', bare' => ["\n" . $json . "\n"];
            yield $shape . ', json fence' => ["```json\n" . $json . "\n```"];
            yield $shape . ', json fence on the same line' => ['```json ' . $json . ' ```'];
            yield $shape . ', fence without a language' => ["```\n" . $json . "\n```"];
            yield $shape . ', longer fence' => ["````json\n" . $json . "\n````"];
            yield $shape . ', longer fence without a language' => ["````\n" . $json . "\n````"];
            yield $shape . ', prose before and after' => ["Here is the \"result\":\n\n```json\n" . $json . "\n```\n\nThen run ```composer ci```."];
            yield $shape . ', prose around a fence without a language' => ["Here is the result:\n```\n" . $json . "\n```\nDone."];
            yield $shape . ', another block before' => ["```bash\necho \"it's\n```\n\n```json\n" . $json . "\n```"];
            yield $shape . ', CRLF' => [str_replace("\n", "\r\n", "Result:\n```json\n" . $json . "\n```\n")];
        }
    }

    #[DataProvider('repliesAroundAResultWithCodeFences')]
    public function testACodeFenceInAStringDoesNotEndTheResult(string $reply): void
    {
        self::assertSame(self::resultWithCodeFences(), (new ConsolidationResultParser())->parse($reply));
    }

    public function testAJsonBlockIsPreferredOverAnEarlierBlock(): void
    {
        $reply = "```\n{\"action\": \"ADD\"}\n```\n\n```json\n{\"action\": \"DELETE\"}\n```";

        self::assertSame(['action' => 'DELETE'], (new ConsolidationResultParser())->parse($reply));
    }

    public function testAJsonBlockIsPreferredOverAnEarlierDraftThatMentionsAJsonBlock(): void
    {
        $draft = json_encode(self::resultWithCodeFences(), JSON_THROW_ON_ERROR);
        $reply = "Draft:\n```\n" . $draft . "\n```\nFinal:\n```json\n{\"action\": \"DELETE\"}\n```";

        self::assertSame(['action' => 'DELETE'], (new ConsolidationResultParser())->parse($reply));
    }

    public function testAJsonBlockMentionedInALaterPlainBlockOrInProseIsNotABlock(): void
    {
        $first = json_encode(self::resultWithCodeFences(), JSON_THROW_ON_ERROR);
        $second = json_encode(['action' => 'DELETE', 'new' => "```\n```json\n{\"ok\":1}\n```\n"], JSON_THROW_ON_ERROR);

        foreach (["```\n" . $second . "\n```", "It was not a ```json block.\n\n```\nnotes\n```"] as $rest) {
            self::assertSame(self::resultWithCodeFences(), (new ConsolidationResultParser())->parse("```\n" . $first . "\n```\n" . $rest));
        }
    }

    public function testAnUnclosedJsonBlockFallsBackToTheFirstBlock(): void
    {
        $reply = "```\n{\"action\": \"ADD\"}\n```\nIt was not a ```json block.";

        self::assertSame(['action' => 'ADD'], (new ConsolidationResultParser())->parse($reply));
    }

    /** In its own process, because PHP keeps the patterns that it compiled with pcre.jit on. */
    #[RunInSeparateProcess]
    public function testALongTextWithManyEscapesIsReadWithoutJit(): void
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1000000');
        $result = ['action' => 'ADD', 'new' => str_repeat("\n", 600_000)];

        self::assertSame($result, (new ConsolidationResultParser())->parse(json_encode($result, JSON_THROW_ON_ERROR)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function resultsWithADuplicateKey(): iterable
    {
        yield 'top level' => ['{"action":"NO_DURABLE_LEARNING","action":"ADD"}', 'action'];
        yield 'escaped spelling' => ['{"action":"ADD","\u0061ction" : "DELETE"}', 'action'];
        yield 'nested object' => ['{"action":"ADD","overlap_check":{"decision":"a","inspected":[{"x":1}],"decision":"b"}}', 'decision'];
        yield 'object in a list' => ['{"list":[{"a":1},{"b":1,"b":1}]}', 'b'];
        yield 'numeric key' => ['{"1":"a","1":"b"}', '1'];
        yield 'fenced' => ["```json\n{\"action\":\"ADD\",\n\"action\"\n:\"ADD\"}\n```", 'action'];
    }

    #[DataProvider('resultsWithADuplicateKey')]
    public function testRejectsADuplicateKey(string $reply, string $key): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('duplicate key in consolidation result: ' . $key);
        (new ConsolidationResultParser())->parse($reply);
    }

    public function testAcceptsAKeyRepeatedInAnotherObjectOrAsAValue(): void
    {
        $result = [
            'a' => 'a',
            'b' => ['a' => 'b', 'c' => ['a' => '{"a": 1, "a": 2}']],
            'c' => [['a' => 1], ['a' => 1], 'a', 'a'],
            'd\\' => '"d\\": ',
        ];

        self::assertSame($result, (new ConsolidationResultParser())->parse(json_encode($result, JSON_THROW_ON_ERROR)));
    }

    /** @return array<string, mixed> */
    private static function resultWithCodeFences(): array
    {
        return [
            'action' => 'ADD',
            'new' => "Run \"this\" für C:\\tmp\\:\n```bash\ncomposer ci\n```\nor\n```\nmake ci\n```\nand reply with\n```json\n{\"ok\": true}\n```",
            'validation' => ['```json []```', '```', 'a `code` span and a ```json'],
            'overlap_check' => ['inspected' => ['```'], 'max_overlap_percent' => 0],
        ];
    }
}
