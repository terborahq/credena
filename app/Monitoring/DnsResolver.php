<?php

/*
 * Credena
 *
 * Copyright (c) 2026 Association NAMINGO
 * Copyright (c) 2026 Credena contributors
 *
 * Licensed under the GNU Affero General Public License v3.0.
 * See the LICENSE file distributed with this software for the full license text.
 *
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Monitoring;

use LibDNS\Decoder\Decoder;
use LibDNS\Decoder\DecoderFactory;
use LibDNS\Encoder\Encoder;
use LibDNS\Encoder\EncoderFactory;
use LibDNS\Messages\MessageFactory;
use LibDNS\Messages\MessageTypes;
use LibDNS\Records\QuestionFactory;
use LibDNS\Records\ResourceClasses;
use LibDNS\Records\ResourceTypes;
use RuntimeException;
use Swoole\Coroutine\Socket;

final class DnsResolver
{
    private const TIMEOUT = 3.0;
    private ?Socket $socket = null;
    private Encoder $encoder;
    private Decoder $decoder;

    public function __construct(private string $resolver, private int $port)
    {
        $this->encoder = (new EncoderFactory())->create();
        $this->decoder = (new DecoderFactory())->create(allowTrailingData: false);
    }

    /** @return list<string> */
    public function addresses(string $name): array
    {
        $query = (new MessageFactory())->create(MessageTypes::QUERY);
        $query->setID(random_int(0, 65535));
        $query->isRecursionDesired(true);
        $question = (new QuestionFactory())->create(ResourceTypes::A);
        $question->setName($name);
        $query->getQuestionRecords()->add($question);
        $payload = $this->encoder->encode($query);
        $request = pack('n', strlen($payload)) . $payload;

        // Retry once on a stale TCP connection. Each coroutine owns its resolver connection.
        $response = $this->exchange($request) ?? $this->exchange($request);
        if ($response === null) {
            throw new RuntimeException('DNS transport failed.');
        }
        $reply = $this->decoder->decode($response);
        if ($reply->getType() !== MessageTypes::RESPONSE || $reply->getID() !== $query->getID()
            || $reply->getOpCode() !== $query->getOpCode() || $reply->isTruncated()
            || count($reply->getQuestionRecords()) !== 1) {
            $this->disconnect();
            throw new RuntimeException('DNS reply did not match the query.');
        }
        foreach ($reply->getQuestionRecords() as $record) {
            if (strtolower((string) $record->getName()) !== $name || $record->getType() !== ResourceTypes::A
                || $record->getClass() !== ResourceClasses::IN) {
                $this->disconnect();
                throw new RuntimeException('DNS reply did not match the question.');
            }
        }
        if ($reply->getResponseCode() === 3) {
            return [];
        }
        if ($reply->getResponseCode() !== 0) {
            throw new RuntimeException('DNS returned an error.');
        }

        $addresses = [];
        foreach ($reply->getAnswerRecords() as $record) {
            if ($record->getType() === ResourceTypes::A && $record->getClass() === ResourceClasses::IN
                && strtolower((string) $record->getName()) === $name) {
                $addresses[] = (string) $record->getData();
            }
        }
        if (!$addresses && count($reply->getAnswerRecords()) > 0) {
            throw new RuntimeException('DNS reply did not contain a direct A record.');
        }
        return $addresses;
    }

    private function exchange(string $request): ?string
    {
        if ($this->socket === null) {
            $family = str_contains($this->resolver, ':') ? AF_INET6 : AF_INET;
            $this->socket = new Socket($family, SOCK_STREAM, STREAM_IPPROTO_TCP);
            if (!$this->socket->connect($this->resolver, $this->port, self::TIMEOUT)) {
                $this->disconnect();
                return null;
            }
        }
        if ($this->socket->sendAll($request, self::TIMEOUT) === strlen($request)) {
            $header = $this->socket->recvAll(2, self::TIMEOUT);
            if (is_string($header) && strlen($header) === 2) {
                $length = unpack('nlength', $header)['length'];
                if ($length >= 12) {
                    $response = $this->socket->recvAll($length, self::TIMEOUT);
                    if (is_string($response) && strlen($response) === $length) {
                        return $response;
                    }
                }
            }
        }
        $this->disconnect();
        return null;
    }

    private function disconnect(): void
    {
        $this->socket?->close();
        $this->socket = null;
    }
}
