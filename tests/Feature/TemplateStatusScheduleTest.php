<?php

use App\Enums\TemplateStatus;
use App\Integrations\Kapso\KapsoException;
use App\Models\Template;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;

beforeEach(function () {
    config()->set([
        'kapso.base_url' => 'https://api.kapso.test/v24.0/',
        'kapso.business_id' => 'business-123',
        'kapso.api_key' => 'test-key',
    ]);
    Http::preventStrayRequests();
});

function templateStatusEvent(): CallbackEvent
{
    $event = collect(Schedule::events())->first(fn ($event): bool => $event instanceof CallbackEvent);

    expect($event)->toBeInstanceOf(CallbackEvent::class);

    return $event;
}

function runTemplateStatusSchedule(): void
{
    templateStatusEvent()->run(app());
}

it('updates every template status with a single request', function () {
    $approved = Template::factory()->createQuietly(['external_id' => '1001', 'status' => TemplateStatus::Pending]);
    $rejected = Template::factory()->createQuietly(['external_id' => '1002', 'status' => TemplateStatus::Pending]);
    Template::factory()->createQuietly(['external_id' => null]);
    Http::fake([
        'https://api.kapso.test/v24.0/business-123/message_templates?limit=100' => Http::response(['data' => [
            ['id' => '1001', 'status' => 'APPROVED'],
            ['id' => '1002', 'status' => 'REJECTED'],
        ]]),
    ]);

    runTemplateStatusSchedule();

    expect($approved->refresh()->status)->toBe(TemplateStatus::Approved)
        ->and($rejected->refresh()->status)->toBe(TemplateStatus::Rejected);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->hasHeader('X-API-Key', 'test-key'));
    Http::assertSentCount(1);
});

it('runs every five minutes to stay below the Meta hourly limit', function () {
    expect(templateStatusEvent()->expression)->toBe('*/5 * * * *');
});

it('keeps the old status and reports the reason when Kapso responds with an error', function () {
    Exceptions::fake();
    $template = Template::factory()->createQuietly(['external_id' => '1001', 'status' => TemplateStatus::Pending]);
    Http::fake([
        'https://api.kapso.test/v24.0/business-123/message_templates?limit=100' => Http::response([
            'error' => ['message' => '(#80008) There have been too many calls to this WhatsApp Business account.', 'code' => 80008],
        ], 400),
    ]);

    runTemplateStatusSchedule();

    expect($template->refresh()->status)->toBe(TemplateStatus::Pending);
    Exceptions::assertReported(fn (KapsoException $exception): bool => str_contains($exception->getMessage(), '80008'));
    Http::assertSentCount(1);
});

it('keeps the old status when Kapso omits the status or the template', function () {
    $withoutStatus = Template::factory()->createQuietly(['external_id' => '1001', 'status' => TemplateStatus::Approved]);
    $missing = Template::factory()->createQuietly(['external_id' => '1002', 'status' => TemplateStatus::Approved]);
    Http::fake([
        'https://api.kapso.test/v24.0/business-123/message_templates?limit=100' => Http::response(['data' => [['id' => '1001']]]),
    ]);

    runTemplateStatusSchedule();

    expect($withoutStatus->refresh()->status)->toBe(TemplateStatus::Approved)
        ->and($missing->refresh()->status)->toBe(TemplateStatus::Approved);
    Http::assertSentCount(1);
});

it('does not call Kapso when no template has been submitted', function () {
    Template::factory()->createQuietly(['external_id' => null]);

    runTemplateStatusSchedule();

    Http::assertNothingSent();
});
