<?php

declare(strict_types=1);

namespace BikeShare\Repository;

use BikeShare\Db\DbInterface;
use BikeShare\Enum\Action;
use Symfony\Component\Clock\ClockInterface;

class HistoryRepository
{
    public function __construct(
        private readonly DbInterface $db,
        private readonly ClockInterface $clock,
    ) {
    }

    public function addItem(
        int $userId,
        int $bikeNum,
        Action $action,
        string $parameter,
        ?int $pairActionId = null,
    ): void {
        $this->db->query(
            'INSERT INTO history (userId, bikeNum, action, parameter, time, pairActionId)
             VALUES (:userId, :bikeNum, :action, :parameter, :time, :pairActionId)',
            [
                'userId' => $userId,
                'bikeNum' => $bikeNum,
                'action' => $action->value,
                'parameter' => $parameter,
                'pairActionId' => $pairActionId,
                'time' => $this->clock->now()->format('Y-m-d H:i:s'),
            ]
        );
    }

    /**
     * Use the latest start for the current holder; never fall back to an older open rental.
     * A backfilled completion of an older rental must not hide that start.
     */
    public function findCurrentRentId(int $bikeNum, int $userId): ?int
    {
        $start = $this->db->query(
            'SELECT id, userId, time, pairActionId FROM history
             WHERE bikeNum = :bikeNum AND action IN (:rentAction, :forceRentAction)
             ORDER BY id DESC LIMIT 1',
            [
                'bikeNum' => $bikeNum,
                'rentAction' => Action::RENT->value,
                'forceRentAction' => Action::FORCE_RENT->value,
            ],
        )->fetchAssoc();
        if ($start === null || (int)$start['userId'] !== $userId || (int)$start['pairActionId'] !== 0) {
            return null;
        }
        $closing = $this->db->query(
            'SELECT h.id FROM history h
             LEFT JOIN history paired ON paired.id = h.pairActionId
             WHERE h.bikeNum = :bikeNum AND h.action IN (:returnAction, :forceReturnAction, :revertAction)
               AND (h.pairActionId = :startId OR (h.id > :afterId AND (
                 paired.id IS NULL OR paired.bikeNum <> h.bikeNum
                 OR paired.action NOT IN (:rentAction, :forceRentAction)
                 OR paired.id >= :latestStartId OR paired.pairActionId <> 0
                 OR h.time < paired.time OR h.time > :startTime
                 OR (h.action = :ordinaryReturn AND h.userId <> paired.userId)
               ))) LIMIT 1',
            [
                'bikeNum' => $bikeNum,
                'startId' => $start['id'], 'afterId' => $start['id'], 'latestStartId' => $start['id'],
                'startTime' => $start['time'],
                'returnAction' => Action::RETURN->value, 'forceReturnAction' => Action::FORCE_RETURN->value,
                'revertAction' => Action::REVERT->value,
                'rentAction' => Action::RENT->value, 'forceRentAction' => Action::FORCE_RENT->value,
                'ordinaryReturn' => Action::RETURN->value,
            ],
        )->fetchAssoc();

        return $closing === null ? (int)$start['id'] : null;
    }

    public function dailyStats(): array
    {

        $result = $this->db->query(
            "SELECT
              DATE(time) AS day,
              SUM(CASE WHEN action = :rentActionSum THEN 1 ELSE 0 END) AS rentCount,
              SUM(CASE WHEN action = :returnActionSum THEN 1 ELSE 0 END) AS returnCount
            FROM history
            WHERE userId IS NOT NULL
              AND action IN (:rentAction, :returnAction)
            GROUP BY day
            ORDER BY day DESC
            LIMIT 60",
            [
                'rentActionSum' => Action::RENT->value,
                'returnActionSum' => Action::RETURN->value,
                'rentAction' => Action::RENT->value,
                'returnAction' => Action::RETURN->value,
            ]
        )->fetchAllAssoc();

        return $result;
    }

    public function userStats(int $year): array
    {
        $yearStart = sprintf('%d-01-01 00:00:00', $year);
        $yearEnd = sprintf('%d-01-01 00:00:00', $year + 1);

        $result = $this->db->query(
            "SELECT
                users.userId,
                userName,
                SUM(CASE WHEN action = :rentActionSum THEN 1 ELSE 0 END) AS rentCount,
                SUM(CASE WHEN action = :returnActionSum THEN 1 ELSE 0 END) AS returnCount,
                COUNT(action) AS totalActionCount
            FROM history
            JOIN users ON users.userId=history.userId
            WHERE time >= :yearStart
              AND time < :yearEnd
            GROUP BY users.userId, users.userName
            ORDER BY totalActionCount DESC",
            [
                'yearStart' => $yearStart,
                'yearEnd' => $yearEnd,
                'rentActionSum' => Action::RENT->value,
                'returnActionSum' => Action::RETURN->value,
            ]
        )->fetchAllAssoc();

        return $result;
    }

    public function findLastBikeRentByUser(int $bikeNumber, int $userId): ?array
    {
        $result = $this->db->query(
            "SELECT
              userId,
              bikeNum,
              time,
              action,
              parameter,
              standId
            FROM history
            WHERE bikeNum = :bikeNumber
              AND userId = :userId
              AND action = :rentAction
            ORDER BY time DESC, id DESC
            LIMIT 1",
            [
                'bikeNumber' => $bikeNumber,
                'userId' => $userId,
                'rentAction' => Action::RENT->value,
            ]
        )->fetchAssoc();

        return $result;
    }

    public function findRentCountByUser(int $userId, \DateTimeImmutable $offsetTime): int
    {
        $result = $this->db->query(
            "SELECT
              COUNT(*) AS rentCount
            FROM history
            WHERE userId = :userId
              AND action = :rentAction
              AND time > :offsetTime",
            [
                'userId' => $userId,
                'offsetTime' => $offsetTime->format('Y-m-d H:i:s'),
                'rentAction' => Action::RENT->value,
            ]
        )->fetchAssoc();

        return (int)($result['rentCount'] ?? 0);
    }

    public function findConfirmationRequest(string $checkCode, int $userId): ?array
    {
        $result = $this->db->query(
            "SELECT
              userId,
              bikeNum,
              time,
              action,
              parameter,
              standId
            FROM history
            WHERE action = :phoneConfirmRequestAction
              AND parameter = :checkCode
              AND userId = :userId
            ORDER BY time DESC, id DESC
            LIMIT 1",
            [
                'checkCode' => $checkCode,
                'userId' => $userId,
                'phoneConfirmRequestAction' => Action::PHONE_CONFIRM_REQUEST->value,
            ]
        )->fetchAssoc();

        return $result;
    }

    public function findBikeTrip(int $bikeNumber, \DateTimeImmutable $startTime): array
    {
        $result = $this->db->query(
            "SELECT time, longitude, latitude
                 FROM `history`
                 LEFT JOIN stands ON stands.standid=history.parameter
                 WHERE bikenum = :bikeNumber
                   AND time > :startTime
                   AND action IN (:returnAction, :forceReturnAction)
                 ORDER BY history.time DESC, history.id DESC",
            [
                'bikeNumber' => $bikeNumber,
                'startTime' => $startTime->format('Y-m-d H:i:s'),
                'returnAction' => Action::RETURN->value,
                'forceReturnAction' => Action::FORCE_RETURN->value,
            ]
        )->fetchAllAssoc();

        return $result;
    }

    /**
     * Finds the second-to-last RETURN or FORCE_RETURN action for a bike.
     * This is used to find where the bike was before the current return.
     * Returns array with 'standId' (parameter) and 'time' of the return, or null if not found.
     */
    public function findPreviousBikeReturn(int $bikeNumber): ?array
    {
        $result = $this->db->query(
            "SELECT
              parameter AS standId,
              time
            FROM history
            WHERE bikeNum = :bikeNumber
              AND action IN (:returnAction, :forceReturnAction)
            ORDER BY time DESC, id DESC
            LIMIT 1, 1",
            [
                'bikeNumber' => $bikeNumber,
                'returnAction' => Action::RETURN->value,
                'forceReturnAction' => Action::FORCE_RETURN->value,
            ]
        )->fetchAssoc();

        return $result ?: null;
    }

    public function findLastRentTime(int $bikeNum, int $userId): ?\DateTimeImmutable
    {
        $result = $this->db->query(
            "SELECT time FROM history
             WHERE bikeNum = :bikeNum AND userId = :userId
               AND action IN (:rentAction, :forceRentAction)
             ORDER BY time DESC, id DESC LIMIT 1",
            [
                'bikeNum' => $bikeNum,
                'userId' => $userId,
                'rentAction' => Action::RENT->value,
                'forceRentAction' => Action::FORCE_RENT->value,
            ]
        );

        if ($result->rowCount() !== 1) {
            return null;
        }

        // rowCount() === 1 above guarantees this first (and only) fetchAssoc()
        // call on this result returns a row, not null.
        return new \DateTimeImmutable($result->fetchAssoc()['time']);
    }

    /** A return inserted by app:migrate_rental_history has exactly the time of the next start, so it does not count. */
    public function findLastReturnTime(int $bikeNum, int $userId, \DateTimeImmutable $before): ?\DateTimeImmutable
    {
        $result = $this->db->query(
            "SELECT time FROM history
             WHERE bikeNum = :bikeNum AND userId = :userId AND time < :before
               AND action IN (:returnAction, :forceReturnAction)
             ORDER BY time DESC, id DESC LIMIT 1",
            [
                'bikeNum' => $bikeNum,
                'userId' => $userId,
                'before' => $before->format('Y-m-d H:i:s'),
                'returnAction' => Action::RETURN->value,
                'forceReturnAction' => Action::FORCE_RETURN->value,
            ]
        );

        if ($result->rowCount() !== 1) {
            return null;
        }

        // rowCount() === 1 above guarantees this first (and only) fetchAssoc()
        // call on this result returns a row, not null.
        return new \DateTimeImmutable($result->fetchAssoc()['time']);
    }

    /**
     * @return array{standId: int, standName: string}|null
     */
    public function findLastReturnStand(int $bikeNum): ?array
    {
        $result = $this->db->query(
            "SELECT parameter, standName
             FROM stands
             LEFT JOIN history ON stands.standId = parameter
             WHERE bikeNum = :bikeNum
               AND action IN (:returnAction, :forceReturnAction)
             ORDER BY time DESC, history.id DESC
             LIMIT 1",
            [
                'bikeNum' => $bikeNum,
                'returnAction' => Action::RETURN->value,
                'forceReturnAction' => Action::FORCE_RETURN->value,
            ]
        );

        if ($result->rowCount() !== 1) {
            return null;
        }

        $row = $result->fetchAssoc();

        return [
            'standId' => (int)$row['parameter'],
            'standName' => $row['standName'],
        ];
    }

    public function findLastRentCode(int $bikeNum): ?string
    {
        $result = $this->db->query(
            "SELECT parameter
             FROM history
             WHERE bikeNum = :bikeNum
               AND action IN (:rentAction, :forceRentAction)
             ORDER BY time DESC, id DESC
             LIMIT 1",
            [
                'bikeNum' => $bikeNum,
                'rentAction' => Action::RENT->value,
                'forceRentAction' => Action::FORCE_RENT->value,
            ]
        );

        if ($result->rowCount() !== 1) {
            return null;
        }

        // rowCount() === 1 above guarantees this first (and only) fetchAssoc()
        // call on this result returns a row, not null.
        return str_pad($result->fetchAssoc()['parameter'], 4, '0', STR_PAD_LEFT);
    }

    public function findCreditHistoryByUser(int $userId, int $limit = 100, int $offset = 0): array
    {
        $result = $this->db->query(
            "SELECT
              id,
              time,
              action,
              parameter
            FROM history
            WHERE userId = :userId
              AND action = :creditChangeAction
            ORDER BY time DESC, id DESC
            LIMIT :limit OFFSET :offset",
            [
                'userId' => $userId,
                'creditChangeAction' => Action::CREDIT_CHANGE->value,
                'limit' => $limit,
                'offset' => $offset,
            ]
        )->fetchAllAssoc();

        return $result;
    }

    /**
     * Returns last N trips (rent then return) for a user.
     * Each trip has: rentTime, bikeNumber, returnTime, standName (to), fromStandName (from).
     *
     * @return array<int, array{
     *   rentTime: string,
     *   bikeNumber: int,
     *   returnTime: string|null,
     *   standName: string|null,
     *   fromStandName: string|null
     * }>
     */
    public function findUserTripHistory(int $userId, int $limit = 10): array
    {
        // The return recorded as closing the rental wins, whoever wrote it; unpaired returns are matched by guess.
        $rows = $this->db->query(
            "SELECT
              h.bikeNum AS bikeNumber,
              h.time AS rentTime,
              c.time AS returnTime,
              s.standName,
              (SELECT s2.standName FROM history r2
               LEFT JOIN stands s2 ON s2.standId = r2.parameter
               WHERE r2.bikeNum = h.bikeNum
                 AND r2.action IN (:returnAction3, :forceReturnAction3) AND r2.time < h.time
               ORDER BY r2.time DESC, r2.id DESC LIMIT 1) AS fromStandName
            FROM (
              SELECT t.id, t.bikeNum, t.time,
                COALESCE(
                  (SELECT p.id FROM history p
                   WHERE p.pairActionId = t.id AND p.action IN (:returnAction, :forceReturnAction)
                   ORDER BY p.time ASC, p.id ASC LIMIT 1),
                  (SELECT r.id FROM history r
                   WHERE r.userId = t.userId AND r.bikeNum = t.bikeNum AND r.pairActionId IS NULL
                     AND r.action IN (:returnAction2, :forceReturnAction2) AND r.time >= t.time
                   ORDER BY r.time ASC, r.id ASC LIMIT 1)
                ) AS closingId
              FROM history t
              WHERE t.userId = :userId AND t.action IN (:rentAction, :forceRentAction)
              ORDER BY t.time DESC, t.id DESC
              LIMIT :limit
            ) h
            LEFT JOIN history c ON c.id = h.closingId
            LEFT JOIN stands s ON s.standId = c.parameter
            ORDER BY h.time DESC, h.id DESC",
            [
                'userId' => $userId,
                'rentAction' => Action::RENT->value,
                'forceRentAction' => Action::FORCE_RENT->value,
                'returnAction' => Action::RETURN->value,
                'forceReturnAction' => Action::FORCE_RETURN->value,
                'returnAction2' => Action::RETURN->value,
                'forceReturnAction2' => Action::FORCE_RETURN->value,
                'returnAction3' => Action::RETURN->value,
                'forceReturnAction3' => Action::FORCE_RETURN->value,
                'limit' => $limit,
            ]
        )->fetchAllAssoc();

        return $rows;
    }
}
