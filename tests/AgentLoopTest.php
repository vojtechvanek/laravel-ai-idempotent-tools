<?php

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use VojtechVanek\IdempotentTools\Tests\Fixtures\ApprovedRefundOrder;
use VojtechVanek\IdempotentTools\Tests\Fixtures\RefundByOrderOnly;
use VojtechVanek\IdempotentTools\Tests\Fixtures\RefundOrder;
use VojtechVanek\IdempotentTools\Tests\Fixtures\SupportAgent;

const REFUND = ['orderId' => 'A-1001', 'amount' => 490];

function toolResults(): Collection
{
    $results = new Collection;
    Event::listen(fn (ToolInvoked $event) => $results->push((string) $event->result));

    return $results;
}

it('runs once when the model repeats the call under a new call ID', function () {
    $results = toolResults();
    SupportAgent::fake([
        new ToolCall('call_1', 'RefundOrder', REFUND),
        new ToolCall('call_2', 'RefundOrder', REFUND),
        'Done.',
    ]);

    $response = (new SupportAgent([new RefundOrder]))->prompt('Refund order A-1001');

    expect($response->text)->toBe('Done.')
        ->and(RefundOrder::$refunds)->toBe(1)
        ->and($results)->toHaveCount(2)
        ->and($results[0])->toBe('Refunded 490 for order A-1001.')
        ->and($results[1])->toBe('This action already ran earlier and was not repeated. Its original result: Refunded 490 for order A-1001.')
        ->and(claims()->value('scope'))->toBe('RefundOrder');
});

it('runs once when an approval is resumed twice from the same paused conversation', function () {
    $results = toolResults();
    SupportAgent::fake(['Done.', 'Done.']);

    $paused = [
        new UserMessage('Refund order A-1001'),
        new AssistantMessage('', collect([new ToolCall('call_1', 'RefundOrder', REFUND)])),
    ];

    (new SupportAgent([new ApprovedRefundOrder], $paused))->prompt(Decision::approveAll());
    (new SupportAgent([new ApprovedRefundOrder], $paused))->prompt(Decision::approveAll());

    expect(RefundOrder::$refunds)->toBe(1)
        ->and($results)->toHaveCount(2)
        ->and($results[1])->toStartWith('This action already ran earlier');
});

it('pauses an approvable tool without claiming anything', function () {
    SupportAgent::fake([new ToolCall('call_1', 'RefundOrder', REFUND)]);

    $response = (new SupportAgent([new ApprovedRefundOrder]))->prompt('Refund order A-1001');

    expect($response->hasPendingApprovals())->toBeTrue()
        ->and(claims()->count())->toBe(0);
});

it('runs once on the streaming path', function () {
    $results = toolResults();
    SupportAgent::fake([
        new ToolCall('call_1', 'RefundOrder', REFUND),
        new ToolCall('call_2', 'RefundOrder', REFUND),
        'Done.',
    ]);

    foreach ((new SupportAgent([new RefundOrder]))->stream('Refund order A-1001') as $event) {
        //
    }

    expect(RefundOrder::$refunds)->toBe(1)
        ->and($results)->toHaveCount(2)
        ->and($results[1])->toStartWith('This action already ran earlier');
});

it('returns a validation error to the model and leaves the key free', function () {
    $results = toolResults();
    $tool = new class extends RefundOrder
    {
        public function name(): string
        {
            return 'RefundOrder';
        }

        protected function perform($request): string
        {
            $request->validate(['amount' => 'integer|min:1']);

            return parent::perform($request);
        }
    };
    SupportAgent::fake([
        new ToolCall('call_1', 'RefundOrder', ['orderId' => 'A-1001', 'amount' => 0]),
        new ToolCall('call_2', 'RefundOrder', REFUND),
        'Done.',
    ]);

    (new SupportAgent([$tool]))->prompt('Refund order A-1001');

    expect($results[0])->toContain('must be at least 1')
        ->and($results[1])->toBe('Refunded 490 for order A-1001.')
        ->and(RefundOrder::$refunds)->toBe(1);
});

it('lets a tool choose its scope and the fields that define the action', function () {
    $results = toolResults();
    $tool = new class extends RefundByOrderOnly
    {
        public function name(): string
        {
            return 'RefundOrder';
        }
    };
    SupportAgent::fake([
        new ToolCall('call_1', 'RefundOrder', REFUND),
        new ToolCall('call_2', 'RefundOrder', ['orderId' => 'A-1001', 'amount' => 4900]),
        'Done.',
    ]);

    (new SupportAgent([$tool]))->prompt('Refund order A-1001');

    expect(RefundOrder::$refunds)->toBe(1)
        ->and($results[1])->toStartWith('This action already ran earlier')
        ->and(claims()->value('scope'))->toBe('refunds');
});
