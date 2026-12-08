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

use App\Lib\Input;
use InvalidArgumentException;
use LibDNS\Decoder\DecoderFactory;
use LibDNS\Encoder\EncoderFactory;
use LibDNS\Messages\MessageFactory;
use LibDNS\Messages\MessageTypes;
use LibDNS\Records\QuestionFactory;
use LibDNS\Records\ResourceClasses;
use LibDNS\Records\ResourceQTypes;
use LibDNS\Records\ResourceTypes;
use LibDNS\Records\TypeDefinitions\FieldDefinitionFactory;
use LibDNS\Records\TypeDefinitions\TypeDefinitionFactory;
use LibDNS\Records\TypeDefinitions\TypeDefinitionManager;
use RuntimeException;
use UnexpectedValueException;

final class AxfrInventory
{
    public static function zones(mixed $input): array
    {
        $names = Input::text($input, 'AXFR zones', 6400);
        $zones = preg_split('/[\s,;]+/u', $names, -1, PREG_SPLIT_NO_EMPTY);
        if (!$zones || count($zones) > 100) {
            throw new InvalidArgumentException('Enter between 1 and 100 AXFR zones.');
        }
        $normalized = [];
        foreach ($zones as $zone) {
            $zone = trim($zone, '.');
            $ascii = $zone === '' ? false : idn_to_ascii($zone, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES, INTL_IDNA_VARIANT_UTS46);
            if (!$ascii || !filter_var($ascii, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || filter_var($ascii, FILTER_VALIDATE_IP)) {
                throw new InvalidArgumentException('Enter valid DNS zone names.');
            }
            $normalized[strtolower($ascii)] = true;
        }
        return array_map('strval', array_keys($normalized));
    }

    public static function serverAddress(mixed $input): string
    {
        $server = Input::text($input, 'AXFR server IP', 45);
        $address = filter_var($server, FILTER_VALIDATE_IP) ? inet_pton($server) : false;
        if ($address === false || trim($address, "\0") === '') {
            throw new InvalidArgumentException('Enter the authorized DNS server’s IPv4 or IPv6 address.');
        }
        return $server;
    }

    public function download(string $server, array $zones, string $directory): iterable
    {
        $server = self::serverAddress($server);
        $endpoint = str_contains($server, ':') ? "tcp://[$server]:53" : "tcp://$server:53";
        $deadline = microtime(true) + 1200;
        foreach ($zones as $zone) {
            $file = @fopen("$directory/$zone.axfr", 'xb');
            if ($file === false) {
                throw new RuntimeException("Could not stage the AXFR download for $zone.");
            }
            $remaining = $deadline - microtime(true);
            $socket = $remaining > 0 ? @stream_socket_client($endpoint, $code, $message, min(5, $remaining)) : false;
            try {
                if ($socket === false) {
                    throw new RuntimeException('Could not connect to the server on TCP port 53.');
                }
                yield from $this->transfer($socket, $file, $zone, $deadline);
                if (!fflush($file)) {
                    throw new RuntimeException('Could not save the zone transfer.');
                }
            } catch (RuntimeException | InvalidArgumentException $error) {
                throw new RuntimeException("AXFR failed for $zone. " . $error->getMessage(), previous: $error);
            } finally {
                if ($socket !== false) {
                    fclose($socket);
                }
                fclose($file);
            }
        }
    }

    private function transfer($socket, $file, string $zone, float $deadline): iterable
    {
        $id = random_int(0, 65535);
        $query = (new MessageFactory())->create(MessageTypes::QUERY);
        $query->setID($id);
        $question = (new QuestionFactory())->create(ResourceQTypes::AXFR);
        $question->setName($zone);
        $query->getQuestionRecords()->add($question);
        $message = (new EncoderFactory())->create()->encode($query);
        $request = pack('n', strlen($message)) . $message;
        stream_set_timeout($socket, 5);
        if (@fwrite($socket, $request) !== strlen($request)) {
            throw new RuntimeException('Could not send the transfer request.');
        }

        // Only SOA and NS RDATA are needed. Keep other record types opaque.
        $definitions = new class(new TypeDefinitionFactory(), new FieldDefinitionFactory()) extends TypeDefinitionManager {
            public function getTypeDefinition(int $recordType)
            {
                return parent::getTypeDefinition(in_array($recordType, [ResourceTypes::SOA, ResourceTypes::NS], true) ? $recordType : 0);
            }
        };
        $decoder = (new DecoderFactory())->create($definitions, allowTrailingData: false);
        $soa = null;
        $suffix = '.' . $zone;
        while (true) {
            $size = self::read($socket, 2, $deadline);
            $length = unpack('nlength', $size)['length'];
            if ($length < 12) {
                throw new RuntimeException('The server returned an invalid DNS message.');
            }
            $frame = self::read($socket, $length, $deadline);
            if (fwrite($file, $size . $frame) !== $length + 2) {
                throw new RuntimeException('Could not cache the zone transfer.');
            }
            try {
                $reply = $decoder->decode($frame);
            } catch (UnexpectedValueException | InvalidArgumentException) {
                throw new RuntimeException('The server returned a malformed DNS message.');
            }
            if ($reply->getType() !== MessageTypes::RESPONSE || $reply->getID() !== $id || $reply->getOpCode() !== $query->getOpCode()
                || $reply->isTruncated() || $reply->getResponseCode() !== 0 || !$reply->isAuthoritative()) {
                throw new RuntimeException('The server refused or could not complete the authorized zone transfer.');
            }
            $questions = $reply->getQuestionRecords();
            if (count($questions) > 1 || ($soa === null && count($questions) !== 1)) {
                throw new RuntimeException('The response did not match the requested zone.');
            }
            foreach ($questions as $record) {
                if (strtolower((string) $record->getName()) !== $zone || $record->getType() !== ResourceQTypes::AXFR || $record->getClass() !== ResourceClasses::IN) {
                    throw new RuntimeException('The response did not match the requested zone.');
                }
            }
            $answers = $reply->getAnswerRecords();
            $position = 0;
            foreach ($answers as $record) {
                $position++;
                $name = strtolower((string) $record->getName());
                if ($record->getType() === ResourceTypes::SOA && $record->getClass() === ResourceClasses::IN && $name === $zone) {
                    $signature = $record->getTTL() . ' ' . strtolower((string) $record->getData());
                    if ($soa === null) {
                        $soa = $signature;
                    } elseif ($soa === $signature && $position === count($answers)) {
                        return;
                    } else {
                        throw new RuntimeException('The transfer did not end with the initial SOA record.');
                    }
                } elseif ($soa === null || $record->getType() === ResourceTypes::SOA) {
                    throw new RuntimeException('The transfer did not begin and end with the zone’s SOA.');
                } elseif ($record->getType() === ResourceTypes::NS && $record->getClass() === ResourceClasses::IN
                    && ZoneInventory::isDelegation($name, $suffix)) {
                    yield $name;
                }
            }
            if ($position === 0) {
                throw new RuntimeException('The server returned an empty transfer message.');
            }
        }
    }

    private static function read($socket, int $length, float $deadline): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $timeout = min(5, $deadline - microtime(true));
            if ($timeout <= 0) {
                throw new RuntimeException('The transfer timed out.');
            }
            stream_set_timeout($socket, (int) $timeout, (int) (($timeout - (int) $timeout) * 1000000));
            $chunk = @fread($socket, $length - strlen($bytes));
            if ($chunk === '' || $chunk === false) {
                throw new RuntimeException('The connection closed or timed out before the transfer finished.');
            }
            $bytes .= $chunk;
        }
        return $bytes;
    }
}
