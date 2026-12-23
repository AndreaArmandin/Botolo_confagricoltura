<?php

use App\Enums\TemplateStatus;
use App\Filament\Resources\Templates\Pages\ListTemplates;
use App\Models\Template;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    config()->set([
        'kapso.base_url' => 'https://api.kapso.test/v24.0/',
        'kapso.business_id' => 'business-123',
        'kapso.api_key' => 'test-key',
    ]);
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create());
});

it('updates the statuses shown in the table with a single request', function () {
    $template = Template::factory()->createQuietly(['external_id' => '1001', 'status' => TemplateStatus::Pending]);
    Http::fake([
        'https://api.kapso.test/v24.0/business-123/message_templates?limit=100' => Http::response(['data' => [
            ['id' => '1001', 'status' => 'APPROVED'],
        ]]),
    ]);

    Livewire::test(ListTemplates::class)
        ->callAction('syncStatuses')
        ->assertNotified('1 template aggiornato')
        ->assertTableColumnStateSet('status', TemplateStatus::Approved, $template);

    expect($template->refresh()->status)->toBe(TemplateStatus::Approved);
    Http::assertSentCount(1);
});

it('says when the statuses are already up to date', function () {
    Template::factory()->createQuietly(['external_id' => '1001', 'status' => TemplateStatus::Approved]);
    Http::fake([
        'https://api.kapso.test/v24.0/business-123/message_templates?limit=100' => Http::response(['data' => [
            ['id' => '1001', 'status' => 'APPROVED'],
        ]]),
    ]);

    Livewire::test(ListTemplates::class)
        ->callAction('syncStatuses')
        ->assertNotified('Gli stati sono già aggiornati');
});

it('explains that Meta is blocking the requests and keeps the old status', function () {
    $template = Template::factory()->createQuietly(['external_id' => '1001', 'status' => TemplateStatus::Pending]);
    Http::fake([
        'https://api.kapso.test/v24.0/business-123/message_templates?limit=100' => Http::response([
            'error' => ['message' => '(#80008) There have been too many calls to this WhatsApp Business account.', 'code' => 80008],
        ], 400),
    ]);

    Livewire::test(ListTemplates::class)
        ->callAction('syncStatuses')
        ->assertNotified('Troppe richieste a WhatsApp');

    expect($template->refresh()->status)->toBe(TemplateStatus::Pending);
});

it('tells the user when Kapso cannot be reached', function () {
    Template::factory()->createQuietly(['external_id' => '1001', 'status' => TemplateStatus::Pending]);
    Http::fake([
        'https://api.kapso.test/v24.0/business-123/message_templates?limit=100' => Http::failedConnection(),
    ]);

    Livewire::test(ListTemplates::class)
        ->callAction('syncStatuses')
        ->assertNotified('Sincronizzazione non riuscita');
});

it('does not call Kapso again within the same minute', function () {
    Template::factory()->createQuietly(['external_id' => '1001', 'status' => TemplateStatus::Pending]);
    Http::fake([
        'https://api.kapso.test/v24.0/business-123/message_templates?limit=100' => Http::response(['data' => [
            ['id' => '1001', 'status' => 'PENDING'],
        ]]),
    ]);

    Livewire::test(ListTemplates::class)
        ->callAction('syncStatuses')
        ->callAction('syncStatuses')
        ->assertNotified('Hai appena sincronizzato');

    Http::assertSentCount(1);
});
