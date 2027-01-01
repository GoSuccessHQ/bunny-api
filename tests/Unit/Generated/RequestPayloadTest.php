<?php

declare(strict_types=1);

namespace GoSuccess\Bunny\Tests\Unit\Generated;

use GoSuccess\Bunny\Http\Connection;
use GoSuccess\Bunny\Http\Response;
use GoSuccess\Bunny\MagicContainers\Model\ContainerProbe;
use GoSuccess\Bunny\MagicContainers\Model\ContainerProbes;
use GoSuccess\Bunny\MagicContainers\Model\HttpGetProbe;
use GoSuccess\Bunny\Shield\Model\CustomRuleConfiguration;
use GoSuccess\Bunny\Shield\Model\ShieldZoneSettings;
use GoSuccess\Bunny\Shield\ShieldClient;
use GoSuccess\Bunny\Tests\Support\MockHttpClient;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The JSON that generated models and resources send in special cases.
 */
#[CoversNothing]
final class RequestPayloadTest extends TestCase
{
    public function testSendsEmptyNestedModelsAsObjects(): void
    {
        $http = new MockHttpClient(new Response(200, '{"data":{}}'));
        new ShieldClient('key', httpClient: $http)->zones->create(pullZoneId: 1, shieldZone: new ShieldZoneSettings());
        self::assertSame('{"pullZoneId":1,"shieldZone":{}}', $http->bodies[0]);

        $probes = new ContainerProbes(readiness: new ContainerProbe(httpGet: new HttpGetProbe()), liveness: new ContainerProbe());
        self::assertJsonStringEqualsJsonString('{"readiness":{"httpGet":{}},"liveness":{}}', Connection::encodeJson($probes->toArray()));

        $rule = CustomRuleConfiguration::fromArray(['chainedRuleConditions' => [[]]]);
        self::assertSame('{"chainedRuleConditions":[{}]}', Connection::encodeJson($rule->toArray()));
    }

    public function testPayloadsWithEmptyNestedModelsCanBeReadAgain(): void
    {
        $rule = CustomRuleConfiguration::fromArray(['chainedRuleConditions' => [[]]])->toArray();
        self::assertEquals($rule, CustomRuleConfiguration::fromArray($rule)->toArray());

        $probes = ContainerProbes::fromArray(['readiness' => ['httpGet' => []]])->toArray();
        self::assertSame('{"readiness":{"httpGet":{}}}', Connection::encodeJson(ContainerProbes::fromArray($probes)->toArray()));
    }

    public function testModelsReadFromAResponseKeepEmptyListsAndNulls(): void
    {
        $settings = ['learningModeUntil' => null, 'wafEnabled' => false, 'wafDisabledRules' => []];
        self::assertSame($settings, ShieldZoneSettings::fromArray($settings)->toArray());

        $rule = ['variableTypes' => [], 'transformationTypes' => [], 'chainedRuleConditions' => []];
        self::assertSame(
            '{"variableTypes":{},"transformationTypes":[],"chainedRuleConditions":[]}',
            Connection::encodeJson(CustomRuleConfiguration::fromArray($rule)->toArray()),
        );

        // The payload itself can be read again, too.
        $payload = CustomRuleConfiguration::fromArray($rule)->toArray();
        self::assertEquals($payload, CustomRuleConfiguration::fromArray($payload)->toArray());
    }

    public function testModelsReadFromAResponseLeaveOutWhatTheyCannotRepresent(): void
    {
        // Absent, a list that is null, and values this version does not know: sending
        // an empty value instead would change the setting.
        self::assertSame([], ShieldZoneSettings::fromArray([])->toArray());
        self::assertSame([], ShieldZoneSettings::fromArray(['wafDisabledRules' => null, 'learningModeUntil' => 'not a date'])->toArray());
        self::assertSame([], CustomRuleConfiguration::fromArray(['transformationTypes' => [999_999], 'actionType' => 999_999])->toArray());
    }
}
