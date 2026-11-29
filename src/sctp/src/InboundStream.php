<?php

/**
 * This file is part of the PHP WebRTC package.
 *
 * (c) Amin Yazdanpanah <https://www.aminyazdanpanah.com/#contact>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Webrtc\SCTP;

use Generator;
use Webrtc\Exception\InvalidArgumentException;
use Webrtc\SCTP\Chunk\DataChunk;

/**
 * Class InboundStream
 *
 * Handles the reassembly of incoming SCTP (Stream Control Transmission Protocol) DataChunks
 * into complete user messages for a single SCTP stream. This class maintains message order,
 * supports ordered and unordered delivery, and handles fragmentation and defragmentation
 * according to SCTP specifications.
 *
 * Key responsibilities:
 * - Accepts incoming DataChunks and inserts them into the reassembly buffer.
 * - Detects and prevents duplicate chunks.
 * - Reassembles complete messages from fragment sequences.
 * - Maintains and updates stream sequence numbers for ordered delivery.
 * - Allows pruning of acknowledged or obsolete chunks based on TSN (Transmission Sequence Number).
 *
 * Used in the context of SCTP-based WebRTC data channels to correctly parse and deliver
 * incoming fragmented messages on each stream.
 */
class InboundStream
{
    /** @var DataChunk[] List of DataChunk objects for reassembly. */
    private array $reassembly = [];

    /** @var int Sequence number for ordered chunks. */
    private int $sequenceNumber = 0;

    /** @var int Chunks at the head of the list known not to start a message. */
    private int $skipped = 0;

    /**
     * @var array{int, int}|null First and last TSN of a run of chunks known to follow one another
     *      with no last fragment among them. A chunk cannot be inserted inside such a run, so it is
     *      named by TSN and stays true wherever the run moves in the list.
     */
    private ?array $verified = null;

    /**
     * Adds a DataChunk to the reassembly list in the correct order.
     *
     * @param DataChunk $chunk The DataChunk to add.
     * @throws InvalidArgumentException If a duplicate chunk is detected.
     */
    public function addChunk(DataChunk $chunk): void
    {
        if ($this->isChunkNew($chunk)) {
            $this->reassembly[] = $chunk;
            return;
        }

        // The list is in TSN order and this chunk is not past its end, so its place is the first
        // chunk that is not before it. Found by halving rather than by walking the list.
        $tsn = $chunk->getTsn();
        $low = 0;
        $high = count($this->reassembly) - 1;
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if (SctpUtility::uint32Gt($tsn, $this->reassembly[$middle]->getTsn())) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        if ($this->reassembly[$low]->getTsn() === $tsn) {
            throw new InvalidArgumentException("Duplicate chunk in reassembly");
        }

        array_splice($this->reassembly, $low, 0, [$chunk]);

        if ($low < $this->skipped) {
            // it went in among the chunks already looked at
            $this->skipped = ($chunk->getFlags() & SctpConstant::SCTP_DATA_FIRST_FRAG) ? $low : $this->skipped + 1;
        }
    }

    /**
     * Checks if the chunk is new and should be appended at the end.
     *
     * @param DataChunk $chunk
     * @return bool
     */
    private function isChunkNew(DataChunk $chunk): bool
    {
        return empty($this->reassembly) || SctpUtility::uint32Gt($chunk->getTsn(), end($this->reassembly)->getTsn());
    }

    /**
     * Pops complete messages from the reassembly list.
     *
     * @return Generator Yields tuples of (streamId, protocol, userData).
     */
    public function popMessages(): Generator
    {
        // The message looked at is the one the first chunk with the "first fragment" flag starts.
        // It goes out once every chunk up to one with the "last fragment" flag is there, and the
        // one after it is looked at next. What was learnt on a call is kept for the next one: this
        // used to start again from the head of the list for every chunk received, which a peer
        // sending chunks that never make a message turned into a walk of the whole list each time.
        while (true) {
            $count = count($this->reassembly);
            while ($this->skipped < $count && !($this->reassembly[$this->skipped]->getFlags() & SctpConstant::SCTP_DATA_FIRST_FRAG)) {
                $this->skipped++;
            }
            if ($this->skipped >= $count) {
                return;
            }

            $startPos = $this->skipped;
            $first = $this->reassembly[$startPos];
            if (!($first->getFlags() & SctpConstant::SCTP_DATA_UNORDERED) && SctpUtility::uint16Gt($first->getStreamSeq(), $this->sequenceNumber)) {
                return;
            }

            $pos = $startPos;
            while (true) {
                $chunk = $this->reassembly[$pos];
                if ($this->verified !== null && $chunk->getTsn() === $this->verified[0]) {
                    // the run that starts here was walked before
                    $pos += self::distance($this->verified[0], $this->verified[1]);
                    $chunk = $this->reassembly[$pos];
                }

                if ($chunk->getFlags() & SctpConstant::SCTP_DATA_LAST_FRAG) {
                    yield $this->assembleMessage($startPos, $pos, $chunk);
                    continue 2;
                }

                if ($pos + 1 >= $count || $this->reassembly[$pos + 1]->getTsn() !== SctpUtility::tsnPlusOne($chunk->getTsn())) {
                    // the longer run is the one worth remembering
                    if ($this->verified === null || self::distance($first->getTsn(), $chunk->getTsn()) >= self::distance($this->verified[0], $this->verified[1])) {
                        $this->verified = [$first->getTsn(), $chunk->getTsn()];
                    }
                    return;
                }
                $pos++;
            }
        }
    }

    /**
     * How many TSNs lie between two of them, the second one being the later.
     */
    private static function distance(int $from, int $to): int
    {
        return ($to - $from + SctpConstant::SCTP_TSN_MODULO) % SctpConstant::SCTP_TSN_MODULO;
    }

    /**
     * Assembles a message from collected chunks and updates the sequence number.
     *
     * @param int $startPos Position of its first chunk in the reassembly array.
     * @param int $pos Position of its last chunk in the reassembly array.
     * @param DataChunk $chunk The last fragment chunk.
     * @return array The assembled message tuple.
     */
    private function assembleMessage(int $startPos, int $pos, DataChunk $chunk): array
    {
        $userData = implode('', array_map(fn(DataChunk $c) => $c->getUserData(), array_slice($this->reassembly, $startPos, $pos - $startPos + 1)));

        $this->reassembly = array_merge(
            array_slice($this->reassembly, 0, $startPos),
            array_slice($this->reassembly, $pos + 1)
        );

        if ($this->verified !== null && SctpUtility::uint32Gte($chunk->getTsn(), $this->verified[0])) {
            // the run was part of what just left
            $this->verified = null;
        }

        if (!($chunk->getFlags() & SctpConstant::SCTP_DATA_UNORDERED) && $chunk->getStreamSeq() === $this->sequenceNumber) {
            $this->sequenceNumber = SctpUtility::uint16Add($this->sequenceNumber, 1);
        }

        return [$chunk->getStreamId(), $chunk->getProtocol(), $userData];
    }

    /**
     * Prunes chunks up to the given TSN.
     *
     * @param int $tsn The TSN up to which chunks should be pruned.
     * @return int The total size of the pruned chunks.
     */
    public function pruneChunks(int $tsn): int
    {
        $pos = -1;
        $size = 0;

        foreach ($this->reassembly as $i => $chunk) {
            if (SctpUtility::uint32Gte($tsn, $chunk->getTsn())) {
                $pos = $i;
                $size += strlen($chunk->getUserData());
            } else {
                break;
            }
        }

        $this->reassembly = array_slice($this->reassembly, $pos + 1);
        $this->skipped = max(0, $this->skipped - ($pos + 1));
        if ($this->verified !== null && SctpUtility::uint32Gte($tsn, $this->verified[0])) {
            $this->verified = null;
        }

        return $size;
    }

    /**
     * @return int
     */
    public function getSequenceNumber(): int
    {
        return $this->sequenceNumber;
    }

    /**
     * @param int $sequenceNumber
     * @return void
     */
    public function setSequenceNumber(int $sequenceNumber): void
    {
        $this->sequenceNumber = $sequenceNumber;
    }

    /**
     * @return DataChunk[]
     */
    public function getReassembly(): array
    {
        return $this->reassembly;
    }

}