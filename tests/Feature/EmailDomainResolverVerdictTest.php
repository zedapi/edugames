<?php

use App\Enums\EmailDomainStatus;
use App\Services\Mail\EmailDomainResolver;
use React\Dns\Model\Message;
use React\Dns\Model\Record;
use React\Dns\Query\TimeoutException;

function dnsAnswer(int $rcode, array $answers = []): Message
{
    $message = new Message;
    $message->rcode = $rcode;
    $message->answers = $answers;

    return $message;
}

function mxRecord(string $target, int $priority = 10): Record
{
    return new Record('example.test', Message::TYPE_MX, Message::CLASS_IN, 300, ['priority' => $priority, 'target' => $target]);
}

function addressRecord(string $address, int $type = Message::TYPE_A): Record
{
    return new Record('example.test', $type, Message::CLASS_IN, 300, $address);
}

/**
 * @param  array<int, Message|Throwable>  $answers  one per query, in order
 */
function fakeResolver(array $answers): EmailDomainResolver
{
    return new class($answers) extends EmailDomainResolver
    {
        public function __construct(private array $answers) {}

        protected function query(string $domain, int $type): Message
        {
            $answer = array_shift($this->answers);

            if ($answer instanceof Throwable) {
                throw $answer;
            }

            return $answer ?? dnsAnswer(Message::RCODE_OK);
        }
    };
}

it('calls a domain dead when the name does not exist', function (): void {
    $resolver = fakeResolver([dnsAnswer(Message::RCODE_NAME_ERROR)]);

    expect($resolver->lookup('nowhere.example')->value)->toBe(EmailDomainStatus::Dead->value);
});

it('calls a domain dead on a null MX, localhost MX or IP-literal MX', function (array $answers): void {
    expect(fakeResolver([dnsAnswer(Message::RCODE_OK, $answers)])->lookup('dead.example')->value)
        ->toBe(EmailDomainStatus::Dead->value);
})->with([
    'null mx' => [[mxRecord('', 0)]],
    'root mx' => [[mxRecord('.', 0)]],
    'localhost' => [[mxRecord('localhost')]],
    'ip literal' => [[mxRecord('203.0.113.10')]],
]);

it('calls a domain dead when it has neither MX nor address records', function (): void {
    $resolver = fakeResolver([
        dnsAnswer(Message::RCODE_OK),
        dnsAnswer(Message::RCODE_OK),
        dnsAnswer(Message::RCODE_OK),
    ]);

    expect($resolver->lookup('empty.example')->value)->toBe(EmailDomainStatus::Dead->value);
});

it('calls a domain ok on a deliverable MX and on an address-only domain', function (array $answers, string $expected): void {
    expect(fakeResolver($answers)->lookup('live.example')->value)->toBe($expected);
})->with([
    'mx' => [[dnsAnswer(Message::RCODE_OK, [mxRecord('mx1.live.example')])], 'ok'],
    'a only' => [[
        dnsAnswer(Message::RCODE_OK),
        dnsAnswer(Message::RCODE_OK, [addressRecord('203.0.113.10')]),
        dnsAnswer(Message::RCODE_OK),
    ], 'ok'],
    'aaaa only' => [[
        dnsAnswer(Message::RCODE_OK),
        dnsAnswer(Message::RCODE_OK),
        dnsAnswer(Message::RCODE_OK, [addressRecord('2001:db8::1', Message::TYPE_AAAA)]),
    ], 'ok'],
    'one deliverable target among dead ones' => [[
        dnsAnswer(Message::RCODE_OK, [mxRecord('localhost'), mxRecord('mx2.live.example')]),
    ], 'ok'],
]);

it('never calls a domain dead on a server failure, a timeout or an exception', function (array $answers): void {
    expect(fakeResolver($answers)->lookup('unsure.example')->value)->toBe(EmailDomainStatus::Unknown->value);
})->with([
    'servfail' => [[dnsAnswer(Message::RCODE_SERVER_FAILURE)]],
    'refused' => [[dnsAnswer(Message::RCODE_REFUSED)]],
    'timeout' => [[new TimeoutException('timed out')]],
    'exception' => [[new RuntimeException('socket is gone')]],
    'address lookup fails after an empty MX answer' => [[
        dnsAnswer(Message::RCODE_OK),
        new RuntimeException('socket is gone'),
    ]],
]);

it('treats a domain with no dot as unknown rather than dead', function (): void {
    expect(fakeResolver([])->lookup('localhost')->value)->toBe(EmailDomainStatus::Unknown->value);
});
