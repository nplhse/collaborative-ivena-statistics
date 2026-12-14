<?php

declare(strict_types=1);

namespace App\Tests\Feedback\Unit\UI\Http;

use App\Feedback\UI\Http\FeedbackSubmissionInput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(FeedbackSubmissionInput::class)]
final class FeedbackSubmissionInputTest extends TestCase
{
    /** @return iterable<string, array{mixed, ?string}> */
    public static function routeNames(): iterable
    {
        yield 'route name' => ['app_explore_hospital_list', 'app_explore_hospital_list'];
        yield 'dots and digits' => ['admin.dashboard2', 'admin.dashboard2'];
        yield 'missing' => [null, null];
        yield 'empty' => ['', null];
        yield 'blank' => ['   ', null];
        yield 'slash and exclamation mark' => ['invalid/route!', null];
        yield 'leading space' => [' app_home', null];
        yield 'trailing newline' => ["app_home\n", null];
        yield 'not a string' => [42, null];
    }

    #[DataProvider('routeNames')]
    public function testRouteNameKeepsOnlyPlainRouteNames(mixed $raw, ?string $expected): void
    {
        $routeName = FeedbackSubmissionInput::routeName($raw);

        self::assertSame($expected, $routeName);
    }

    /** @return iterable<string, array{mixed, mixed, array{route_params: array<string, mixed>, extra: array<mixed>}}> */
    public static function contexts(): iterable
    {
        yield 'both given' => ['{"id":1}', '{"tab":"map"}', ['route_params' => ['id' => 1], 'extra' => ['tab' => 'map']]];
        yield 'internal route params are dropped' => ['{"id":1,"_locale":"de"}', '', ['route_params' => ['id' => 1], 'extra' => []]];
        yield 'numeric route param keys are dropped' => ['[7,8]', '', ['route_params' => [], 'extra' => []]];
        yield 'invalid route params JSON' => ['{oops', '{"tab":"map"}', ['route_params' => [], 'extra' => ['tab' => 'map']]];
        yield 'invalid extra JSON' => ['{"id":1}', '{bad-json', ['route_params' => ['id' => 1], 'extra' => []]];
        yield 'JSON scalars' => ['"text"', '5', ['route_params' => [], 'extra' => []]];
        yield 'blank' => ['  ', '  ', ['route_params' => [], 'extra' => []]];
        yield 'missing' => [null, null, ['route_params' => [], 'extra' => []]];
    }

    /** @param array{route_params: array<string, mixed>, extra: array<mixed>} $expected */
    #[DataProvider('contexts')]
    public function testContextDecodesRouteParamsAndExtraContext(mixed $routeParams, mixed $extra, array $expected): void
    {
        $context = FeedbackSubmissionInput::context($routeParams, $extra);

        self::assertSame($expected, $context);
    }

    /** @return iterable<string, array{mixed, mixed, string}> */
    public static function honeypots(): iterable
    {
        yield 'both empty' => ['', '', ''];
        yield 'both missing' => [null, null, ''];
        yield 'website filled' => [' https://spammer.example ', '', 'https://spammer.example'];
        yield 'subject filled' => [null, 'Great offer', 'Great offer'];
        yield 'both filled' => ['a', 'b', 'ab'];
    }

    #[DataProvider('honeypots')]
    public function testHoneypotJoinsBothTrimmedFields(mixed $website, mixed $subject, string $expected): void
    {
        $honeypot = FeedbackSubmissionInput::honeypot($website, $subject);

        self::assertSame($expected, $honeypot);
    }

    /** @return iterable<string, array{mixed, ?int}> */
    public static function renderTimes(): iterable
    {
        yield 'timestamp' => ['1764410390', 1764410390];
        yield 'surrounding spaces' => [' 42 ', 42];
        yield 'integer' => [42, 42];
        yield 'empty' => ['', null];
        yield 'missing' => [null, null];
        yield 'letters' => ['12a', null];
        yield 'negative' => ['-5', null];
        yield 'decimal' => ['1.5', null];
    }

    #[DataProvider('renderTimes')]
    public function testRenderedAtAcceptsWholeNumbersOnly(mixed $raw, ?int $expected): void
    {
        $renderedAt = FeedbackSubmissionInput::renderedAt($raw);

        self::assertSame($expected, $renderedAt);
    }
}
