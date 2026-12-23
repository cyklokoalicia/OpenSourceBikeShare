<?php

declare(strict_types=1);

namespace BikeShare\Command;

use BikeShare\Enum\Action;
use BikeShare\Db\DbInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:migrate_rental_history', description: 'Fill and normalize unambiguous historical rental pairs')]
class MigrateRentalHistoryCommand extends Command
{
    // Separate forced actions were introduced in November 2014 (5d64acd).
    private const LEGACY_RETURN_BEFORE = '2014-11-12 00:00:00';
    private const REPEATED_RENT_SECONDS = 2;

    private array $deletions = [];
    private array $failedQrReturns = [];
    private array $missingReturns = [];
    private array $unrepairedStarts = [];
    private array $historicalCompletions = [];
    private array $historicalEndIds = [];
    private array $legacyForcedReturns = [];
    private array $chainStarts = [];
    private array $repeatedReturns = [];
    private array $reassignedReturns = [];
    private array $technicalEvents = [];
    private array $technicalLinks = [];
    private array $revertPairs = [];
    private array $reorderedPairs = [];

    public function __construct(private readonly DbInterface $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('bike', null, InputOption::VALUE_REQUIRED, 'Process only this bike number')
            ->addOption('repair', null, InputOption::VALUE_NONE, 'Also insert missing returns and delete invalid rows')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview changes without modifying database')
            ->setHelp('Scans the full history. Add -v for event IDs, inserted rows and skip reasons.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $bike = $input->getOption('bike');
        $bikeNumber = $bike === null ? null : filter_var($bike, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($bikeNumber === false) {
            $io->error('--bike must be a positive integer.');

            return Command::INVALID;
        }

        $apply = !(bool)$input->getOption('dry-run');
        $repair = (bool)$input->getOption('repair');
        $io->writeln($apply ? 'Migrating rental history.' : 'Previewing rental history; no changes will be written.');
        $this->deletions = [];
        $this->failedQrReturns = [];
        $this->missingReturns = [];
        $this->unrepairedStarts = [];
        if ($repair) {
            // Rows are compared, copied and printed in UTC, whatever the server's timezone is.
            $this->db->query("SET time_zone = '+00:00'");
            $this->failedQrReturns = $this->findFailedQrReturns($bikeNumber);
            $this->deletions = $this->findUnknownActions($bikeNumber);
        }
        $reverts = $this->analyzeLinks($bikeNumber);
        if ($repair) {
            // Without a repeated rent its neighbours become adjacent, which can change their links.
            while (($repeatedRents = $this->findRepeatedRents($bikeNumber)) !== []) {
                $this->deletions += $repeatedRents;
                $reverts = $this->analyzeLinks($bikeNumber);
            }
            $this->findMissingReturns($bikeNumber);
        }
        foreach ($this->legacyForcedReturns as $event) {
            $output->writeln(
                sprintf(
                    'Normalize legacy return %d: %s -> %s',
                    $event['id'],
                    Action::RETURN->value,
                    Action::FORCE_RETURN->value,
                ),
                OutputInterface::VERBOSITY_VERBOSE,
            );
            if ($apply) {
                $this->updateLegacyReturnAction($event);
            }
        }
        $revertsChanged = 0;
        foreach ($this->revertPairs as $correction) {
            if ($correction['event']['pairActionId'] !== null) {
                continue;
            }
            ++$revertsChanged;
            $output->writeln(
                sprintf('Pair revert %d -> rent %d', $correction['event']['id'], $correction['rentId']),
                OutputInterface::VERBOSITY_VERBOSE,
            );
            if ($apply) {
                $this->updatePair($correction['event'], $correction['rentId']);
            }
        }
        foreach ($this->technicalLinks as $event) {
            $output->writeln(
                sprintf('Clear technical event %d -> event %d', $event['id'], $event['pairActionId']),
                OutputInterface::VERBOSITY_VERBOSE,
            );
            if ($apply) {
                $this->updatePair($event, null);
            }
        }
        foreach ($this->reassignedReturns as $correction) {
            $return = $correction['event'];
            $output->writeln(
                sprintf(
                    'Reassign return %d: rent %d -> rent %d',
                    $return['id'],
                    $return['pairActionId'],
                    $correction['rentId'],
                ),
                OutputInterface::VERBOSITY_VERBOSE,
            );
            if ($apply) {
                $this->updatePair($return, $correction['rentId']);
            }
        }
        foreach ($this->repeatedReturns as $return) {
            $output->writeln(
                sprintf('Clear repeated return %d -> rent %d', $return['id'], $return['pairActionId']),
                OutputInterface::VERBOSITY_VERBOSE,
            );
            if ($apply) {
                $this->updatePair($return, null);
            }
        }
        foreach ($this->chainStarts as $start) {
            $output->writeln(
                sprintf('Clear chain link on rent %d -> return %d', $start['id'], $start['pairActionId']),
                OutputInterface::VERBOSITY_VERBOSE,
            );
            if ($apply) {
                $this->updatePair($start, null);
            }
        }
        $previous = [];
        $changed = 0;
        $unchanged = count($this->historicalCompletions);
        $emptyServiceEvents = 0;
        $skipped = [];
        foreach ($this->iterateEvents($bikeNumber) as $event) {
            $bikeId = (int)$event['bikeNum'];
            $action = Action::tryFrom($event['action']);
            if (
                $action !== null && !in_array($action, [
                    Action::RENT, Action::FORCE_RENT, Action::RETURN, Action::FORCE_RETURN, Action::REVERT,
                ], true)
            ) {
                continue;
            }
            if (isset($this->reorderedPairs[$event['id']])) {
                if (in_array($action, [Action::RETURN, Action::FORCE_RETURN], true)) {
                    ++$unchanged;
                    $previous[$bikeId] = $event;
                }
                continue;
            }
            $isFirstEvent = !array_key_exists($bikeId, $previous);
            $start = $previous[$bikeId] ?? null;
            $previous[$bikeId] = $event;
            if (isset($this->technicalEvents[$event['id']]) || isset($this->revertPairs[$event['id']])) {
                continue;
            }
            if ($action === Action::REVERT || $action === null) {
                if ($event['action'] === '' && $bikeId === 0 && (int)$event['userId'] === 0) {
                    ++$emptyServiceEvents;
                    $output->writeln(
                        sprintf('Ignore history %d: empty action without bike or user', $event['id']),
                        OutputInterface::VERBOSITY_VERBOSE,
                    );
                } else {
                    $reason = $action === Action::REVERT
                        ? (isset($reverts[$event['id']]) ? 'unpaired_revert' : 'revert') : 'unknown_action';
                    $this->skip($event, $reason, $skipped, $output);
                }
                continue;
            }
            if (in_array($action, [Action::RENT, Action::FORCE_RENT], true)) {
                if (
                    in_array($start['action'] ?? null, [Action::RENT->value, Action::FORCE_RENT->value], true)
                    && !($start['afterRevert'] ?? false)
                    && !isset($this->historicalCompletions[$start['id']])
                    && !isset($this->missingReturns[$start['id']])
                ) {
                    $reason = $this->unrepairedStarts[$start['id']] ?? 'superseded_start';
                    $this->skip($start, $reason, $skipped, $output);
                }
                // Legacy REVERT writes an extra RENT/RETURN. Do not infer a trip from that pair.
                if (($start['action'] ?? null) === Action::REVERT->value) {
                    $previous[$bikeId]['afterRevert'] = true;
                    $this->skip($event, 'start_after_revert', $skipped, $output);
                }
                continue;
            }
            $reason = $this->invalidPairReason($start, $event);
            if ($reason === 'no_adjacent_start' && $bikeId > 0) {
                if ($isFirstEvent) {
                    $reason = $action === Action::RETURN ? 'initial_return' : 'initial_force_return';
                } elseif (
                    in_array($start['action'] ?? null, [Action::RETURN->value, Action::FORCE_RETURN->value], true)
                ) {
                    $reason = $action === Action::RETURN ? 'return_after_return' : 'force_return_after_return';
                }
            }
            if ($reason !== null) {
                if (!isset($this->failedQrReturns[$event['id']])) {
                    $this->skip($event, $reason, $skipped, $output);
                }
                continue;
            }
            unset($this->failedQrReturns[$event['id']]);
            if ($start['pairActionId'] === null && $event['pairActionId'] !== null) {
                ++$unchanged;
                continue;
            }
            $output->writeln(
                sprintf('Pair return %d -> rent %d', $event['id'], $start['id']),
                OutputInterface::VERBOSITY_VERBOSE,
            );
            if ($apply) {
                // Persist the closing link first; an interrupted normalization can be resumed safely.
                if ($event['pairActionId'] === null) {
                    $this->updatePair($event, (int)$start['id']);
                }
                if ($start['pairActionId'] !== null) {
                    $this->updatePair($start, null);
                }
            }
            ++$changed;
        }

        foreach ($previous as $event) {
            if (
                in_array($event['action'] ?? null, [Action::RENT->value, Action::FORCE_RENT->value], true)
                && !($event['afterRevert'] ?? false)
                && !isset($this->historicalCompletions[$event['id']])
            ) {
                $this->skip($event, 'no_return', $skipped, $output);
            }
        }

        $this->deletions += $this->failedQrReturns;
        $this->applyRepairs($apply, $output);

        $io->table(['Result', 'Count'], [
            ...($repair ? $this->repairCounters($apply) : []),
            ['Recognized historical completions', count($this->historicalCompletions)],
            [
                $apply ? 'Legacy return actions normalized' : 'Legacy return actions to normalize',
                count($this->legacyForcedReturns),
            ],
            [$apply ? 'Cancellations linked' : 'Cancellations to link', $revertsChanged],
            ['Already linked cancellations', count($this->revertPairs) - $revertsChanged],
            ['Recognized technical revert events', count($this->technicalEvents)],
            [$apply ? 'Technical links cleared' : 'Technical links to clear', count($this->technicalLinks)],
            [$apply ? 'Return links reassigned' : 'Return links to reassign', count($this->reassignedReturns)],
            [
                $apply ? 'Repeated return links cleared' : 'Repeated return links to clear',
                count($this->repeatedReturns),
            ],
            [$apply ? 'Chain links cleared' : 'Chain links to clear', count($this->chainStarts)],
            [$apply ? 'Pairs updated' : 'Pairs to update', $changed],
            ['Already linked', $unchanged],
            ['Ignored empty actions without bike or user', $emptyServiceEvents],
            ['Skipped returns/events', array_sum($skipped)],
        ]);
        foreach ($skipped as $reason => $count) {
            $io->writeln(sprintf('%s: %d', $reason, $count));
        }

        return Command::SUCCESS;
    }

    /** Collects every link correction without writing; returns the recognized reverts. */
    private function analyzeLinks(?int $bikeNumber): array
    {
        $this->legacyForcedReturns = [];
        $this->chainStarts = [];
        $this->repeatedReturns = [];
        $this->reassignedReturns = [];
        $this->technicalEvents = [];
        $this->technicalLinks = [];
        $this->revertPairs = [];
        $this->reorderedPairs = [];
        $this->historicalCompletions = [];
        $this->historicalEndIds = [];
        $this->findHistoricalCompletions($bikeNumber);
        $reverts = $this->findTechnicalRevertEvents($bikeNumber);
        $this->repeatedReturns = $this->findRepeatedReturnLinks($bikeNumber);
        $this->chainStarts = $this->findInterruptedStartLinks($bikeNumber);
        $this->chainStarts += $this->findStartsWithOwnPair($bikeNumber);
        $this->reassignedReturns = $this->findMislinkedReturns($bikeNumber);
        $this->repeatedReturns += $this->findRepeatedReturnLinks($bikeNumber);
        $this->chainStarts += $this->findStartsWithOwnPair($bikeNumber);
        $this->chainStarts += $this->findChainStarts($bikeNumber);
        $this->revertPairs = $this->findRevertPairs($reverts);
        $this->legacyForcedReturns = $this->findLegacyForcedReturns($bikeNumber);

        return $reverts;
    }

    private function findFailedQrReturns(?int $bikeNumber): array
    {
        return $bikeNumber !== null ? [] : $this->findUnlinkedRows(
            'h.bikeNum = 0 AND h.action = :action',
            ['action' => Action::RETURN->value],
            'failed QR return',
        );
    }

    private function findUnknownActions(?int $bikeNumber): array
    {
        return $bikeNumber === null
            ? $this->findUnlinkedRows("h.action = '' AND h.bikeNum <> 0", [], 'unknown action')
            : $this->findUnlinkedRows(
                "h.action = '' AND h.bikeNum = :bikeNum",
                ['bikeNum' => $bikeNumber],
                'unknown action',
            );
    }

    /** A linked row may still be evidence for another event, so it is never offered for deletion. */
    private function findUnlinkedRows(string $condition, array $params, string $rule): array
    {
        $rows = $this->db->query(
            'SELECT h.* FROM history h
             WHERE ' . $condition . ' AND (h.pairActionId IS NULL OR h.pairActionId = 0)
               AND NOT EXISTS (SELECT 1 FROM history r WHERE r.pairActionId = h.id)
             ORDER BY h.id',
            $params,
        )->fetchAllAssoc();
        $deletions = [];
        foreach ($rows as $row) {
            $deletions[(int)$row['id']] = ['rule' => $rule, 'row' => $row];
        }

        return $deletions;
    }

    private function findRepeatedRents(?int $bikeNumber): array
    {
        $deletions = [];
        foreach ($this->iterateInterruptedStarts($bikeNumber) as ['start' => $start, 'next' => $next]) {
            if ((int)$start['pairActionId'] === 0 && $this->isRepeatedRent($start, $next)) {
                $row = $this->db->query(
                    'SELECT * FROM history WHERE id = :id',
                    ['id' => $start['id']],
                )->fetchAssoc();
                $deletions[(int)$start['id']] = ['rule' => 'repeated rent', 'row' => $row];
            }
        }

        return $deletions;
    }

    private function findMissingReturns(?int $bikeNumber): void
    {
        foreach ($this->iterateInterruptedStarts($bikeNumber) as $interruption) {
            ['start' => $start, 'next' => $next] = $interruption;
            if ((int)$start['pairActionId'] !== 0 || $this->isRepeatedRent($start, $next)) {
                continue;
            }
            $forced = $next['action'] === Action::FORCE_RENT->value;
            $stand = $forced ? $interruption['startStand'] : $interruption['nextStand'];
            $reason = match (true) {
                (int)$start['userId'] <= 0, (int)$next['userId'] <= 0 => 'unknown_holder',
                $next['time'] < $start['time'] => 'time_goes_backwards',
                $stand === null => 'unknown_stand',
                default => null,
            };
            if ($reason !== null) {
                $this->unrepairedStarts[(int)$start['id']] = $reason;
                continue;
            }
            $this->missingReturns[(int)$start['id']] = [
                'userId' => $forced ? $next['userId'] : $start['userId'],
                'bikeNum' => $start['bikeNum'],
                'time' => $next['time'],
                'action' => $forced ? Action::FORCE_RETURN->value : Action::RETURN->value,
                'parameter' => (string)$stand,
                'standId' => $stand,
                'pairActionId' => (int)$start['id'],
            ];
        }
    }

    private function isRepeatedRent(array $start, array $next): bool
    {
        return $start['action'] === Action::RENT->value && $next['action'] === Action::RENT->value
            && (int)$start['userId'] > 0 && (int)$start['userId'] === (int)$next['userId']
            && abs(strtotime($next['time'] . ' UTC') - strtotime($start['time'] . ' UTC'))
                <= self::REPEATED_RENT_SECONDS;
    }

    /**
     * Yields starts that nothing refers to and that another start of the same bike follows directly.
     *
     * @return iterable<array{start: array, next: array, startStand: ?int, nextStand: ?int}>
     */
    private function iterateInterruptedStarts(?int $bikeNumber): iterable
    {
        $starts = [Action::RENT->value, Action::FORCE_RENT->value];
        $returns = [Action::RETURN->value, Action::FORCE_RETURN->value];
        $previous = [];
        $stands = [];
        foreach ($this->iterateEvents($bikeNumber) as $event) {
            if (
                Action::tryFrom($event['action']) !== null
                && !in_array($event['action'], [...$starts, ...$returns, Action::REVERT->value], true)
            ) {
                continue;
            }
            $isStart = in_array($event['action'], $starts, true);
            if ($isStart && isset($this->reorderedPairs[$event['id']])) {
                continue;
            }
            $bikeId = (int)$event['bikeNum'];
            $start = $previous[$bikeId] ?? null;
            $event['service'] = ($start['action'] ?? null) === Action::REVERT->value
                || isset($this->technicalEvents[$event['id']]);
            $previous[$bikeId] = $event;
            if (in_array($event['action'], $returns, true)) {
                $stands[$bikeId] = $this->returnStand($event);
            }
            if (!$isStart || $event['service']) {
                continue;
            }
            $interrupted = in_array($start['action'] ?? null, $starts, true);
            $startStand = $stands[$bikeId] ?? null;
            if ($interrupted && isset($this->historicalCompletions[$start['id']])) {
                $stands[$bikeId] = $this->returnStand($this->historicalCompletions[$start['id']]);
            } elseif ($interrupted && $event['action'] === Action::RENT->value) {
                // The bike was returned in between, nobody knows where; only a handover keeps the stand.
                $stands[$bikeId] = null;
            }
            if ((int)$event['standId'] > 0) {
                $stands[$bikeId] = (int)$event['standId'];
            }
            if (
                $interrupted && $bikeId > 0 && !$start['service']
                && !$this->hasOtherReferences([(int)$start['id']], [])
            ) {
                yield [
                    'start' => $start,
                    'next' => $event,
                    'startStand' => $startStand,
                    'nextStand' => $stands[$bikeId] ?? null,
                ];
            }
        }
    }

    private function returnStand(array $return): ?int
    {
        $stand = (int)$return['standId'];
        if ($stand <= 0 && ctype_digit($return['parameter'])) {
            $stand = (int)$return['parameter'];
        }

        return $stand > 0 ? $stand : null;
    }

    private function applyRepairs(bool $apply, OutputInterface $output): void
    {
        foreach ($this->missingReturns as $row) {
            $output->writeln(
                'Insert ' . $this->encodeRow($row),
                OutputInterface::VERBOSITY_VERBOSE | OutputInterface::OUTPUT_RAW,
            );
            if ($apply) {
                $this->insertMissingReturn($row);
            }
        }
        foreach ($this->deletions as $deletion) {
            // The printed row is the only copy left, so --quiet does not hide it.
            $output->writeln(
                sprintf('Delete history (%s): %s', $deletion['rule'], $this->encodeRow($deletion['row'])),
                OutputInterface::VERBOSITY_QUIET | OutputInterface::OUTPUT_RAW,
            );
            if ($apply) {
                $this->deleteRow($deletion['row']);
            }
        }
    }

    private function encodeRow(array $row): string
    {
        return json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function insertMissingReturn(array $row): void
    {
        $affected = $this->db->query(
            'INSERT INTO history (userId, bikeNum, time, action, parameter, standId, pairActionId)
             SELECT :userId, s.bikeNum, :time, :action, :parameter, :standId, s.id FROM history s
             WHERE s.id = :pairActionId AND s.bikeNum = :bikeNum
               AND (s.pairActionId IS NULL OR s.pairActionId = 0)
               AND NOT EXISTS (SELECT 1 FROM history r WHERE r.pairActionId = s.id)',
            $row,
        )->rowCount();
        if ($affected !== 1) {
            throw new \RuntimeException(
                sprintf('History %d changed during migration; rerun the preview.', $row['pairActionId']),
            );
        }
    }

    private function deleteRow(array $row): void
    {
        $conditions = array_map(
            static fn (string $column): string => sprintf('h.`%1$s` <=> :%1$s', $column),
            array_keys($row),
        );
        // A join, because MySQL does not allow a subquery on the table that rows are deleted from.
        $affected = $this->db->query(
            'DELETE h FROM history h LEFT JOIN history r ON r.pairActionId = h.id
             WHERE r.id IS NULL AND ' . implode(' AND ', $conditions),
            $row,
        )->rowCount();
        if ($affected !== 1) {
            throw new \RuntimeException(
                sprintf('History %d changed during migration; rerun the preview.', $row['id']),
            );
        }
    }

    /** @return list<array{string, int}> */
    private function repairCounters(bool $apply): array
    {
        $inserted = array_count_values(array_column($this->missingReturns, 'action'));
        $deleted = array_count_values(array_column($this->deletions, 'rule'));
        [$insert, $delete] = $apply ? ['inserted', 'deleted'] : ['to insert', 'to delete'];

        return [
            ['Forced returns ' . $insert, $inserted[Action::FORCE_RETURN->value] ?? 0],
            ['Returns ' . $insert, $inserted[Action::RETURN->value] ?? 0],
            ['Repeated rents ' . $delete, $deleted['repeated rent'] ?? 0],
            ['Failed QR returns ' . $delete, $deleted['failed QR return'] ?? 0],
            ['Unknown actions ' . $delete, $deleted['unknown action'] ?? 0],
        ];
    }

    private function findHistoricalCompletions(?int $bikeNumber): void
    {
        $previous = [];
        foreach ($this->iterateEvents($bikeNumber) as $event) {
            $action = Action::tryFrom($event['action']);
            if (
                $action !== null && !in_array($action, [
                Action::RENT, Action::FORCE_RENT, Action::RETURN, Action::FORCE_RETURN, Action::REVERT,
                ], true)
            ) {
                continue;
            }
            $bikeId = (int)$event['bikeNum'];
            $start = $previous[$bikeId] ?? null;
            $event['afterRevert'] = ($start['action'] ?? null) === Action::REVERT->value;
            $previous[$bikeId] = $event;
            if (
                $bikeId <= 0 || !in_array($action, [Action::RENT, Action::FORCE_RENT], true)
                || !in_array($start['action'] ?? null, [Action::RENT->value, Action::FORCE_RENT->value], true)
                || $start['afterRevert'] || (int)$start['userId'] <= 0 || (int)$start['pairActionId'] !== 0
            ) {
                continue;
            }
            $ends = $this->db->query(
                'SELECT * FROM history WHERE pairActionId = :id',
                ['id' => $start['id']],
            )->fetchAllAssoc();
            if (count($ends) !== 1) {
                continue;
            }
            $end = $ends[0];
            if (
                (int)$end['bikeNum'] !== $bikeId || (int)$end['id'] <= (int)$event['id']
                || !in_array($end['action'], [Action::RETURN->value, Action::FORCE_RETURN->value], true)
                || $end['time'] < $start['time'] || $end['time'] > $event['time']
                || ($end['action'] === Action::RETURN->value && (int)$end['userId'] !== (int)$start['userId'])
                || $this->hasOtherReferences([(int)$end['id']], [])
            ) {
                continue;
            }
            $this->historicalCompletions[(int)$start['id']] = $end;
            $this->historicalEndIds[(int)$end['id']] = true;
        }
    }

    private function findLegacyForcedReturns(?int $bikeNumber): array
    {
        $previous = [];
        $returns = [];
        foreach ($this->iterateEvents($bikeNumber) as $event) {
            $action = Action::tryFrom($event['action']);
            if (
                $action !== null && !in_array($action, [
                    Action::RENT, Action::FORCE_RENT, Action::RETURN, Action::FORCE_RETURN, Action::REVERT,
                ], true)
            ) {
                continue;
            }
            $bikeId = (int)$event['bikeNum'];
            $start = $previous[$bikeId] ?? null;
            $event['afterRevert'] = ($start['action'] ?? null) === Action::REVERT->value;
            $previous[$bikeId] = $event;
            if (
                $bikeId <= 0 || $action !== Action::RETURN || !str_starts_with($event['time'], '2014-')
                || $event['time'] >= self::LEGACY_RETURN_BEFORE
                || ($start['action'] ?? null) !== Action::RENT->value || $start['afterRevert']
                || isset($this->technicalEvents[$start['id']]) || isset($this->technicalEvents[$event['id']])
                || (int)$start['userId'] <= 0 || (int)$event['userId'] <= 0
                || (int)$start['userId'] === (int)$event['userId'] || $start['time'] > $event['time']
                || $start['pairActionId'] !== null || (int)$event['pairActionId'] !== (int)$start['id']
            ) {
                continue;
            }
            $ids = [(int)$start['id'], (int)$event['id']];
            if (!$this->hasOtherReferences($ids, $ids)) {
                $returns[(int)$event['id']] = $event;
            }
        }

        return $returns;
    }

    private function updateLegacyReturnAction(array $event): void
    {
        $affected = $this->db->query(
            'UPDATE history SET action = :newAction
             WHERE id = :id AND bikeNum = :bikeNum AND userId = :userId AND action = :oldAction
               AND time = :time AND parameter = :parameter AND pairActionId = :pairActionId',
            [
                'newAction' => Action::FORCE_RETURN->value,
                'id' => $event['id'],
                'bikeNum' => $event['bikeNum'],
                'userId' => $event['userId'],
                'oldAction' => Action::RETURN->value,
                'time' => $event['time'],
                'parameter' => $event['parameter'],
                'pairActionId' => $event['pairActionId'],
            ],
        )->rowCount();
        if ($affected !== 1) {
            throw new \RuntimeException(
                sprintf('History %d changed during migration; rerun the preview.', $event['id']),
            );
        }
    }

    private function findTechnicalRevertEvents(?int $bikeNumber): array
    {
        $recent = [];
        $reverts = [];
        foreach ($this->iterateEvents($bikeNumber) as $event) {
            $action = Action::tryFrom($event['action']);
            if (
                $action !== null && !in_array($action, [
                    Action::RENT, Action::FORCE_RENT, Action::RETURN, Action::FORCE_RETURN, Action::REVERT,
                ], true)
            ) {
                continue;
            }
            $bikeId = (int)$event['bikeNum'];
            $events = $recent[$bikeId] ?? [];
            $recent[$bikeId] = array_slice([...$events, $event], -3);
            if ($bikeId <= 0 || $action !== Action::RETURN || count($events) < 2) {
                continue;
            }
            $start = count($events) === 3 ? $events[0] : null;
            [$revert, $technicalStart] = array_slice($events, -2);
            $swapped = $revert['action'] === Action::RENT->value
                && $technicalStart['action'] === Action::REVERT->value;
            if ($swapped) {
                [$revert, $technicalStart] = [$technicalStart, $revert];
            }
            if (
                $revert['action'] !== Action::REVERT->value || $technicalStart['action'] !== Action::RENT->value
                || (int)$technicalStart['userId'] !== (int)$event['userId']
                || !in_array((int)$technicalStart['userId'], [0, (int)$revert['userId']], true)
                || $technicalStart['time'] < $revert['time']
                || ((int)$technicalStart['userId'] !== 0 && ($technicalStart['time'] !== $revert['time']
                    || $event['time'] !== $revert['time']))
                || ($swapped && ((int)$technicalStart['userId'] !== 0 || $event['time'] !== $revert['time']
                    || $technicalStart['time'] !== $revert['time']))
            ) {
                continue;
            }
            $parameters = explode('|', $revert['parameter']);
            if (
                count($parameters) !== 2 || !ctype_digit($parameters[0]) || !ctype_digit($parameters[1])
                || !ctype_digit($technicalStart['parameter']) || !ctype_digit($event['parameter'])
                || (int)$parameters[0] <= 0 || (int)$parameters[0] !== (int)$event['parameter']
                || (int)$parameters[1] !== (int)$technicalStart['parameter']
            ) {
                continue;
            }
            // The matching code and stand identify restoration records even if a legacy timestamp was edited.
            foreach ([$technicalStart, $event] as $technical) {
                $this->technicalEvents[(int)$technical['id']] = [
                    'rentId' => (int)$technicalStart['id'],
                    'time' => max($revert['time'], $technicalStart['time'], $event['time']),
                ];
                if ($technical['pairActionId'] !== null) {
                    $this->technicalLinks[(int)$technical['id']] = $technical;
                }
            }
            $reverts[(int)$revert['id']] = ['event' => $revert, 'start' => $start];
        }

        return $reverts;
    }

    private function findInterruptedStartLinks(?int $bikeNumber): array
    {
        $previous = [];
        $starts = [];
        foreach ($this->iterateEvents($bikeNumber) as $event) {
            $action = Action::tryFrom($event['action']);
            if (
                $action !== null && !in_array($action, [
                    Action::RENT, Action::FORCE_RENT, Action::RETURN, Action::FORCE_RETURN, Action::REVERT,
                ], true)
            ) {
                continue;
            }
            $bikeId = (int)$event['bikeNum'];
            if (isset($this->technicalEvents[$event['id']])) {
                continue;
            }
            $start = $previous[$bikeId] ?? null;
            $previous[$bikeId] = $event;
            if (
                $bikeId <= 0 || !in_array($action, [Action::RENT, Action::FORCE_RENT, Action::REVERT], true)
                || !in_array($start['action'] ?? null, [Action::RENT->value, Action::FORCE_RENT->value], true)
                || (int)$start['userId'] <= 0 || $start['pairActionId'] === null || $start['time'] > $event['time']
                || $this->hasOtherReferences([(int)$start['id']], [$event['id']])
            ) {
                continue;
            }
            $oldReturn = $this->db->query(
                'SELECT id, bikeNum, action, time FROM history WHERE id = :id',
                ['id' => $start['pairActionId']],
            )->fetchAssoc();
            if (
                $oldReturn !== null && (int)$oldReturn['bikeNum'] === $bikeId
                && in_array($oldReturn['action'], [Action::RETURN->value, Action::FORCE_RETURN->value], true)
                && $oldReturn['time'] <= $start['time']
                && ((int)$oldReturn['id'] < (int)$start['id'] || $oldReturn['time'] < $start['time'])
            ) {
                $starts[(int)$start['id']] = $start;
            }
        }

        return $starts;
    }

    private function findRevertPairs(array $reverts): array
    {
        $pairs = [];
        foreach ($reverts as $id => $group) {
            $event = $group['event'];
            $start = $group['start'];
            if (
                !in_array($start['action'] ?? null, [Action::RENT->value, Action::FORCE_RENT->value], true)
                || isset($this->technicalEvents[$start['id']]) || (int)$start['userId'] <= 0
                || $start['time'] > $event['time']
                || ($start['pairActionId'] !== null && !isset($this->chainStarts[$start['id']]))
                || ($event['pairActionId'] !== null && (int)$event['pairActionId'] !== (int)$start['id'])
                || $this->hasOtherReferences([(int)$start['id'], $id], [(int)$start['id'], $id])
            ) {
                continue;
            }
            $pairs[$id] = ['event' => $event, 'rentId' => (int)$start['id']];
        }

        return $pairs;
    }

    private function findMislinkedReturns(?int $bikeNumber): array
    {
        $recent = [];
        $corrections = [];
        foreach ($this->iterateEvents($bikeNumber) as $event) {
            $action = Action::tryFrom($event['action']);
            if (
                $action !== null && !in_array($action, [
                    Action::RENT, Action::FORCE_RENT, Action::RETURN, Action::FORCE_RETURN, Action::REVERT,
                ], true)
            ) {
                continue;
            }
            $bikeId = (int)$event['bikeNum'];
            $events = $recent[$bikeId] ?? [];
            $event['afterRevert'] = ($events[count($events) - 1]['action'] ?? null) === Action::REVERT->value;
            $recent[$bikeId] = array_slice([...$events, $event], -3);
            if ($bikeId <= 0 || $action !== Action::RETURN || count($events) !== 3) {
                continue;
            }
            [$oldStart, $oldReturn, $start] = $events;
            if (
                !in_array($oldStart['action'], [Action::RENT->value, Action::FORCE_RENT->value], true)
                || !in_array($oldReturn['action'], [Action::RETURN->value, Action::FORCE_RETURN->value], true)
                || !in_array($start['action'], [Action::RENT->value, Action::FORCE_RENT->value], true)
                || $oldStart['afterRevert'] || (int)$oldStart['userId'] <= 0 || (int)$start['userId'] <= 0
                || $oldStart['pairActionId'] !== null
                || (int)$oldReturn['pairActionId'] !== (int)$oldStart['id']
                || (int)$start['pairActionId'] !== (int)$oldReturn['id']
                || (int)$event['pairActionId'] !== (int)$oldStart['id']
                || $oldStart['time'] > $oldReturn['time'] || $oldReturn['time'] > $start['time']
                || $start['time'] > $event['time'] || (int)$start['userId'] !== (int)$event['userId']
                || ($oldReturn['action'] === Action::RETURN->value && $oldStart['userId'] !== $oldReturn['userId'])
            ) {
                continue;
            }
            $ids = [(int)$oldStart['id'], (int)$oldReturn['id'], (int)$event['id']];
            if (
                !$this->hasOtherReferences($ids, [...$ids, (int)$start['id']])
                && $this->hasOnlyLaterParkedReferences($start, $event)
            ) {
                $corrections[(int)$event['id']] = ['event' => $event, 'rentId' => (int)$start['id']];
            }
        }

        return $corrections;
    }

    private function hasOnlyLaterParkedReferences(array $start, array $return): bool
    {
        $references = $this->db->query(
            'SELECT id FROM history WHERE pairActionId = :id',
            ['id' => $start['id']],
        )->fetchAllAssoc();
        if ($references === []) {
            return true;
        }
        $ids = array_map(static fn (array $row): int => (int)$row['id'], $references);
        if (min($ids) <= (int)$return['id']) {
            return false;
        }
        $events = $this->db->query(
            'SELECT id, action, time, pairActionId FROM history
             WHERE bikeNum = :bike AND id > :afterId AND id <= :lastId ORDER BY id',
            ['bike' => $start['bikeNum'], 'afterId' => $return['id'], 'lastId' => max($ids)],
        )->fetchAllAssoc();
        $parkedIds = [];
        $previousTime = $return['time'];
        foreach ($events as $event) {
            if (isset($this->deletions[$event['id']])) {
                continue;
            }
            $action = Action::tryFrom($event['action']);
            if (in_array($action, [Action::RETURN, Action::FORCE_RETURN], true)) {
                if (
                    $event['time'] < $previousTime
                    || ($event['pairActionId'] !== null && (int)$event['pairActionId'] !== (int)$start['id'])
                ) {
                    return false;
                }
                $previousTime = $event['time'];
                $parkedIds[] = (int)$event['id'];
            } elseif ($action === null || in_array($action, [Action::RENT, Action::FORCE_RENT, Action::REVERT], true)) {
                return false;
            }
        }

        // A reference on another bike or from a service event cannot be explained by parked returns.
        return array_diff($ids, $parkedIds) === [];
    }

    private function findRepeatedReturnLinks(?int $bikeNumber): array
    {
        $previousActions = [];
        $starts = [];
        $closed = [];
        $repeated = [];
        foreach ($this->iterateEvents($bikeNumber) as $event) {
            $action = Action::tryFrom($event['action']);
            if (
                $action !== null && !in_array($action, [
                    Action::RENT, Action::FORCE_RENT, Action::RETURN, Action::FORCE_RETURN, Action::REVERT,
                ], true)
            ) {
                continue;
            }
            $bikeId = (int)$event['bikeNum'];
            if ($action === Action::RETURN && isset($this->technicalEvents[$event['id']])) {
                unset($starts[$bikeId]);
                $previousActions[$bikeId] = $action;
                $event['pairActionId'] = $this->technicalEvents[$event['id']]['rentId'];
                $event['time'] = $this->technicalEvents[$event['id']]['time'];
                $closed[$bikeId] = $event;
                continue;
            }
            $afterRevert = ($previousActions[$bikeId] ?? null) === Action::REVERT;
            $previousActions[$bikeId] = $action;
            if (in_array($action, [Action::RENT, Action::FORCE_RENT], true)) {
                unset($closed[$bikeId]);
                $starts[$bikeId] = !$afterRevert && $bikeId > 0 && (int)$event['userId'] > 0 ? $event : null;
                continue;
            }
            if (!in_array($action, [Action::RETURN, Action::FORCE_RETURN], true)) {
                unset($starts[$bikeId], $closed[$bikeId]);
                continue;
            }
            $start = $starts[$bikeId] ?? null;
            unset($starts[$bikeId]);
            if ($start !== null) {
                // Only an existing adjacent closing link can prove a later return link is redundant.
                if (
                    $event['pairActionId'] !== null && (int)$event['pairActionId'] === (int)$start['id']
                    && $start['time'] <= $event['time']
                    && ($action === Action::FORCE_RETURN || (int)$start['userId'] === (int)$event['userId'])
                ) {
                    $closed[$bikeId] = $event;
                }
                continue;
            }
            $closing = $closed[$bikeId] ?? null;
            if (
                $closing !== null
                && ($event['pairActionId'] === null || (int)$event['pairActionId'] === (int)$closing['pairActionId'])
                && $closing['time'] <= $event['time']
            ) {
                if ($event['pairActionId'] !== null) {
                    $repeated[(int)$event['id']] = $event;
                }
                // Parked returns with NULL do not reopen the already closed rental.
                $event['pairActionId'] = $closing['pairActionId'];
                $closed[$bikeId] = $event;
            } else {
                unset($closed[$bikeId]);
            }
        }

        return $repeated;
    }

    private function findStartsWithOwnPair(?int $bikeNumber): array
    {
        $previous = [];
        $starts = [];
        foreach ($this->iterateEvents($bikeNumber) as $event) {
            $action = Action::tryFrom($event['action']);
            if (
                $action !== null && !in_array($action, [
                    Action::RENT, Action::FORCE_RENT, Action::RETURN, Action::FORCE_RETURN, Action::REVERT,
                ], true)
            ) {
                continue;
            }
            $bikeId = (int)$event['bikeNum'];
            $start = $previous[$bikeId] ?? null;
            $event['afterRevert'] = ($start['action'] ?? null) === Action::REVERT->value;
            $previous[$bikeId] = $event;
            $reversed = in_array($action, [Action::RENT, Action::FORCE_RENT], true)
                && in_array($start['action'] ?? null, [Action::RETURN->value, Action::FORCE_RETURN->value], true)
                && (int)$start['pairActionId'] === (int)$event['id'];
            if ($reversed) {
                [$start, $event] = [$event, $start];
                $action = Action::tryFrom($event['action']);
            }
            if (
                $bikeId <= 0 || !in_array($action, [Action::RETURN, Action::FORCE_RETURN], true)
                || !in_array($start['action'] ?? null, [Action::RENT->value, Action::FORCE_RENT->value], true)
                || $start['afterRevert'] || (int)$start['userId'] <= 0
                || (!$reversed && $start['pairActionId'] === null)
                || ($reversed && ($event['afterRevert'] || isset($this->technicalEvents[$event['id']])))
                || $event['pairActionId'] === null || (int)$event['pairActionId'] !== (int)$start['id']
                || $start['time'] > $event['time']
                || ($action === Action::RETURN && (int)$start['userId'] !== (int)$event['userId'])
            ) {
                continue;
            }
            if ($start['pairActionId'] !== null) {
                $oldReturn = $this->db->query(
                    'SELECT id, bikeNum, action, time FROM history WHERE id = :id',
                    ['id' => $start['pairActionId']],
                )->fetchAssoc();
                if (
                    $oldReturn === null || (int)$oldReturn['bikeNum'] !== $bikeId
                    || !in_array($oldReturn['action'], [Action::RETURN->value, Action::FORCE_RETURN->value], true)
                    || $oldReturn['time'] > $start['time']
                    || ((int)$oldReturn['id'] >= (int)$start['id'] && $oldReturn['time'] >= $start['time'])
                ) {
                    continue;
                }
            }
            $ids = [(int)$start['id'], (int)$event['id']];
            if ($this->hasOtherReferences($reversed ? $ids : [(int)$start['id']], $ids)) {
                continue;
            }
            if ($start['pairActionId'] !== null) {
                $starts[(int)$start['id']] = $start;
            }
            if ($reversed) {
                // Preserve the explicit pair when insertion order differs from the recorded trip times.
                $this->reorderedPairs[(int)$start['id']] = true;
                $this->reorderedPairs[(int)$event['id']] = true;
            }
        }

        return $starts;
    }

    private function findChainStarts(?int $bikeNumber): array
    {
        $previous = [];
        $beforePrevious = [];
        $starts = [];
        foreach ($this->iterateEvents($bikeNumber) as $event) {
            $action = Action::tryFrom($event['action']);
            if (
                $action !== null && !in_array($action, [
                    Action::RENT, Action::FORCE_RENT, Action::RETURN, Action::FORCE_RETURN, Action::REVERT,
                ], true)
            ) {
                continue;
            }
            $bikeId = (int)$event['bikeNum'];
            $return = $previous[$bikeId] ?? null;
            $rent = $beforePrevious[$bikeId] ?? null;
            $event['afterRevert'] = ($return['action'] ?? null) === Action::REVERT->value;
            if (
                in_array($action, [Action::RENT, Action::FORCE_RENT], true)
                && $event['pairActionId'] !== null && (int)$event['userId'] > 0
                && in_array($return['action'] ?? null, [Action::RETURN->value, Action::FORCE_RETURN->value], true)
                && in_array($rent['action'] ?? null, [Action::RENT->value, Action::FORCE_RENT->value], true)
                && (int)$event['pairActionId'] === (int)$return['id']
                && $return['pairActionId'] !== null && (int)$return['pairActionId'] === (int)$rent['id']
                && (int)$rent['userId'] > 0 && !$rent['afterRevert']
                && $rent['time'] <= $return['time'] && $return['time'] <= $event['time']
                && ($return['action'] === Action::FORCE_RETURN->value || $return['userId'] === $rent['userId'])
                && !$this->hasOtherReferences(
                    [(int)$rent['id'], (int)$return['id']],
                    [(int)$rent['id'], (int)$return['id'], (int)$event['id']],
                )
            ) {
                $starts[(int)$event['id']] = $event;
            }
            $beforePrevious[$bikeId] = $return;
            $previous[$bikeId] = $event;
        }

        return $starts;
    }

    private function invalidPairReason(?array $start, array $return): ?string
    {
        if (($start['afterRevert'] ?? false) || ($start['action'] ?? null) === Action::REVERT->value) {
            return 'return_after_revert';
        }
        if ($start === null || !in_array($start['action'], [Action::RENT->value, Action::FORCE_RENT->value], true)) {
            return 'no_adjacent_start';
        }
        if ((int)$start['userId'] <= 0) {
            return 'unknown_holder';
        }
        if ($return['time'] < $start['time']) {
            return 'time_goes_backwards';
        }
        if ($return['action'] === Action::RETURN->value && (int)$start['userId'] !== (int)$return['userId']) {
            return 'different_holder';
        }
        if (
            ($start['pairActionId'] !== null && (int)$start['pairActionId'] !== (int)$return['id'])
            || ($return['pairActionId'] !== null && (int)$return['pairActionId'] !== (int)$start['id'])
        ) {
            return 'conflicting_pair';
        }
        $pairIds = [(int)$start['id'], (int)$return['id']];
        if ($this->hasOtherReferences($pairIds, $pairIds)) {
            return 'other_references';
        }

        return null;
    }

    private function skip(array $event, string $reason, array &$skipped, OutputInterface $output): void
    {
        $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
        $output->writeln(
            sprintf('Skip history %d (bike %d): %s', $event['id'], $event['bikeNum'], $reason),
            OutputInterface::VERBOSITY_VERBOSE,
        );
    }

    private function iterateEvents(?int $bikeNumber): iterable
    {
        $afterId = 0;
        do {
            $params = ['afterId' => $afterId];
            $bikeFilter = '';
            if ($bikeNumber !== null) {
                $bikeFilter = ' AND bikeNum = :bikeNum';
                $params['bikeNum'] = $bikeNumber;
            }
            $rows = $this->db->query(
                'SELECT id, bikeNum, userId, action, time, pairActionId, parameter, standId FROM history
                 WHERE id > :afterId' . $bikeFilter . ' ORDER BY id LIMIT 1000',
                $params,
            )->fetchAllAssoc();
            foreach ($rows as $row) {
                $afterId = (int)$row['id'];
                if (isset($this->deletions[$row['id']]) || isset($this->historicalEndIds[$row['id']])) {
                    continue;
                }
                if (isset($this->legacyForcedReturns[$row['id']])) {
                    $row['action'] = Action::FORCE_RETURN->value;
                }
                if (isset($this->reassignedReturns[$row['id']])) {
                    $row['pairActionId'] = $this->reassignedReturns[$row['id']]['rentId'];
                }
                if (isset($this->revertPairs[$row['id']])) {
                    $row['pairActionId'] = $this->revertPairs[$row['id']]['rentId'];
                }
                if (
                    isset($this->repeatedReturns[$row['id']]) || isset($this->chainStarts[$row['id']])
                    || isset($this->technicalLinks[$row['id']])
                ) {
                    $row['pairActionId'] = null;
                }
                yield $row;
            }
        } while (count($rows) === 1000);
    }

    /**
     * @param list<int> $targetIds
     * @param list<int> $allowedIds
     */
    private function hasOtherReferences(array $targetIds, array $allowedIds): bool
    {
        // Include references from other bikes, even when the scan is filtered.
        $placeholders = implode(', ', array_fill(0, count($targetIds), '?'));
        $references = $this->db->query(
            'SELECT id, pairActionId FROM history WHERE pairActionId IN (' . $placeholders . ')',
            $targetIds,
        )->fetchAllAssoc();
        foreach ($this->reassignedReturns + $this->revertPairs as $id => $correction) {
            if (in_array($correction['rentId'], $targetIds, true)) {
                $references[] = ['id' => $id, 'pairActionId' => $correction['rentId']];
            }
        }
        foreach ($references as $reference) {
            // Preview must ignore exactly the links that applying would remove.
            $id = (int)$reference['id'];
            if (isset($this->deletions[$id])) {
                continue;
            }
            $targetId = $this->reassignedReturns[$id]['rentId']
                ?? $this->revertPairs[$id]['rentId'] ?? (int)$reference['pairActionId'];
            if (!in_array($targetId, $targetIds, true)) {
                continue;
            }
            if (
                !in_array($id, $allowedIds, true)
                && !isset($this->chainStarts[$id]) && !isset($this->repeatedReturns[$id])
                && !isset($this->technicalLinks[$id])
            ) {
                return true;
            }
        }

        return false;
    }

    private function updatePair(array $event, ?int $pairActionId): void
    {
        $affected = $this->db->query(
            'UPDATE history SET pairActionId = :newPair
             WHERE id = :id AND bikeNum = :bikeNum AND userId = :userId AND action = :action
               AND time = :time AND parameter = :parameter AND pairActionId <=> :oldPair',
            [
                'newPair' => $pairActionId,
                'id' => $event['id'],
                'bikeNum' => $event['bikeNum'],
                'userId' => $event['userId'],
                'action' => $event['action'],
                'time' => $event['time'],
                'parameter' => $event['parameter'],
                'oldPair' => $event['pairActionId'],
            ],
        )->rowCount();
        if ($affected !== 1) {
            throw new \RuntimeException(
                sprintf('History %d changed during migration; rerun the preview.', $event['id']),
            );
        }
    }
}
