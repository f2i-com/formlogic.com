<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Controllers\ResponseController;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Services\FormService;
use FormLogic\Services\ResponseService;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class LinkedSubmissionTest extends TestCase
{
    public function testNativeKeysResolveAsStringsOnlyForOwnedTargets(): void
    {
        $forms = $this->createStub(FormService::class);
        $field = static fn (string $id, string $target) => [
            'id' => $id, 'type' => 'linked_record',
            'properties' => ['targetFormId' => $target, 'displayFieldIds' => ['ref']],
        ];
        $forms->method('getForm')->willReturnMap([
            ['setup', ['userId' => 'alice', 'fields' => [
                $field('booking', 'bookings'), $field('also', 'bookings'), $field('other', 'private'),
            ]]],
            ['bookings', ['userId' => 'alice']],
            ['private', ['userId' => 'bob']],
        ]);
        $responses = $this->createMock(ResponseService::class);
        $responses->method('getResponse')->willReturn(['id' => '5', 'answers' => [
            'booking' => 1, 'also' => ['1', '2', '003'], 'other' => 1,
        ]]);
        $responses->expects(self::once())->method('getResponsesByIds')
            ->with('bookings', self::identicalTo(['1', '2', '003']))
            ->willReturn([
                ['id' => '1', 'answers' => ['ref' => 'VH-301']],
                ['id' => '2', 'answers' => ['ref' => 'VH-302']],
            ]);
        $controller = new ResponseController($responses, $forms, $this->createStub(SQLiteConnection::class));
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/forms/setup/responses/5')
            ->withAttribute('userId', 'alice');
        $result = $controller->show($request, new Response(), ['formId' => 'setup', 'id' => '5']);
        $record = json_decode((string) $result->getBody(), true, 512, JSON_THROW_ON_ERROR)['response'];
        self::assertSame(1, $record['answers']['booking']);
        self::assertSame('VH-301', $record['_resolved']['booking']['display']);
        self::assertSame(['VH-301', 'VH-302', 'Record not found'], array_column($record['_resolved']['also'], 'display'));
        self::assertSame('Record not found', $record['_resolved']['other']['display']);
    }
}
