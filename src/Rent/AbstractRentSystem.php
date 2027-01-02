<?php

namespace BikeShare\Rent;

use BikeShare\Credit\CreditSystemInterface;
use BikeShare\Rent\BikeCodeGenerator\BikeCodeGeneratorInterface;
use BikeShare\Rent\DTO\RentSystemResult;
use BikeShare\Rent\Enum\RentSystemType;
use BikeShare\Event\BikeRentEvent;
use BikeShare\Event\BikeReturnEvent;
use BikeShare\Event\BikeRevertEvent;
use BikeShare\Event\StackWatchViolationEvent;
use BikeShare\Repository\BikeRepository;
use BikeShare\Repository\HistoryRepository;
use BikeShare\Repository\NoteRepository;
use BikeShare\Repository\StandRepository;
use BikeShare\Repository\UserRepository;
use BikeShare\Enum\Action;
use BikeShare\Enum\StandStatus;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

abstract class AbstractRentSystem implements RentSystemInterface
{
    public function __construct(
        protected readonly BikeRepository $bikeRepository,
        protected readonly CreditSystemInterface $creditSystem,
        protected readonly UserRepository $userRepository,
        protected readonly EventDispatcherInterface $eventDispatcher,
        protected readonly LoggerInterface $logger,
        protected readonly StandRepository $standRepository,
        protected readonly HistoryRepository $historyRepository,
        protected readonly NoteRepository $noteRepository,
        protected readonly RentalCreditCalculator $creditCalculator,
        protected readonly ClockInterface $clock,
        protected readonly BikeCodeGeneratorInterface $codeGenerator,
        protected readonly bool $stackWatchEnabled,
        protected readonly bool $isSmsSystemEnabled,
        protected readonly bool $forceStack,
    ) {
    }

    public function rentBike(int $userId, int $bikeId, bool $force = false): RentSystemResult
    {
        $bike = $this->bikeRepository->findItem($bikeId);
        if (empty($bike)) {
            return $this->error('bike.rent.error.not_found', ['bikeNumber' => $bikeId]);
        }

        $stackViolation = null;
        if ($force === false) {
            if ($bike['userId'] == $userId) {
                return $this->error(
                    'bike.rent.error.already_rented_by_current_user',
                    ['bikeNumber' => $bikeId, 'currentCode' => $bike['currentCode']]
                );
            } elseif (!empty($bike['userId'])) {
                return $this->error('bike.rent.error.already_rented', ['bikeNumber' => $bikeId]);
            }

            if (!$this->creditSystem->isEnoughCreditForRent($userId)) {
                return $this->error(
                    'bike.rent.error.insufficient_credit',
                    [
                        'minRequiredCredit' => $this->creditSystem->getMinRequiredCredit(),
                        'creditCurrency' => $this->creditSystem->getCreditCurrency(),
                    ]
                );
            }

            $rentedBikedByUser = $this->bikeRepository->findRentedBikesByUserId($userId);
            $countRented = count($rentedBikedByUser);

            $user = $this->userRepository->findItem($userId);
            $limit = $user['userLimit'];

            if ($countRented >= $limit) {
                if ($limit == 0) {
                    return $this->error('bike.rent.error.zero_limit');
                } else {
                    return $this->error('bike.rent.error.limit', ['count' => $limit]);
                }
            }

            $standid = (int)$bike['currentStand'];
            $stand = $this->standRepository->findItem($standid);
            if (empty($stand)) {
                return $this->error('bike.rent.error.not_found', ['bikeNumber' => $bikeId]);
            }
            $status = StandStatus::from($stand['status']);

            if ($status === StandStatus::INACTIVE) {
                return $this->error('bike.rent.error.inactive_stand');
            }
            if (!$status->isRentablePublic() && $user['privileges'] < 1) {
                return $this->error('bike.rent.error.service_stand');
            }

            if ($this->forceStack || $this->stackWatchEnabled) {
                $stackTopBike = $this->standRepository->findLastReturnedBikeOnStand($standid);

                // An unknown stack top (no bike here was ever returned to this stand) is not a violation.
                $isStackViolation = $stackTopBike !== null && $stackTopBike !== $bikeId;
                if ($this->stackWatchEnabled && $isStackViolation) {
                    $stackViolation = new StackWatchViolationEvent(
                        $bikeId,
                        (int)$userId,
                        $stackTopBike,
                        $stand['standName'] ?? ''
                    );
                }

                if ($this->forceStack && $isStackViolation) {
                    if ($stackViolation !== null) {
                        $this->eventDispatcher->dispatch($stackViolation);
                    }

                    return $this->error(
                        'bike.rent.error.stack_top_bike',
                        ['bikeNumber' => $bikeId, 'stackTopBike' => $stackTopBike]
                    );
                }
            }
        }

        $currentCode = $bike['currentCode'];
        $note = $bike['notes'];

        $newCode = $this->codeGenerator->generate();

        $isAssigned = $this->bikeRepository->assignToUser($bikeId, $userId, $newCode, onlyIfFree: !$force);
        if (!$force && !$isAssigned) {
            // Another request took the bike after it was checked above.
            $bike = $this->bikeRepository->findItem($bikeId);
            if ($bike['userId'] == $userId) {
                return $this->error(
                    'bike.rent.error.already_rented_by_current_user',
                    ['bikeNumber' => $bikeId, 'currentCode' => $bike['currentCode']]
                );
            }

            return $this->error('bike.rent.error.already_rented', ['bikeNumber' => $bikeId]);
        }

        $this->historyRepository->addItem(
            $userId,
            $bikeId,
            $force ? Action::FORCE_RENT : Action::RENT,
            $newCode,
        );

        // Only now: a rider who lost the bike to another request must not be reported as having taken it.
        if ($stackViolation !== null) {
            $this->eventDispatcher->dispatch($stackViolation);
        }

        $this->eventDispatcher->dispatch(
            new BikeRentEvent($bikeId, $userId, $force)
        );

        return $this->success(
            'bike.rent.success',
            [
                'bikeNumber' => $bikeId,
                'currentCode' => $currentCode,
                'newCode' => $newCode,
                'hasNote' => $note ? 'true' : 'false',
                'note' => $note ?? '',
            ]
        );
    }

    public function returnBike(
        int $userId,
        int $bikeId,
        string $standName,
        ?string $note = null,
        bool $force = false
    ): RentSystemResult {
        $stand = strtoupper($standName);

        $standData = $this->standRepository->findItemByName($stand);
        if (empty($standData)) {
            return $this->error('bike.return.error.stand_not_found', ['standName' => $stand]);
        }

        $standId = (int)$standData['standId'];

        $bike = $this->bikeRepository->findItem($bikeId);

        if ($force === false) {
            if (empty($bike) || $bike['userId'] != $userId) {
                return $this->error('bike.return.error.no_rented_bikes');
            }
        } elseif (empty($bike)) {
            return $this->error('bike.rent.error.not_found', ['bikeNumber' => $bikeId]);
        }

        $pairActionId = !empty($bike['userId'])
            ? $this->historyRepository->findCurrentRentId($bikeId, (int)$bike['userId'])
            : null;

        $currentCode = $bike['currentCode'];

        $isReturned = $this->bikeRepository->returnToStand($bikeId, $standId, $force ? null : $userId);
        if (!$force && !$isReturned) {
            // Another request returned the bike first: it has already been charged and recorded.
            return $this->error('bike.return.error.no_rented_bikes');
        }

        $userNote = null;
        if ($note) {
            $userNote = trim($note);
            $this->noteRepository->addNoteToBike($bikeId, $userId, $userNote);
        } else {
            $note = $this->noteRepository->findBikeNote($bikeId)[0]['note'] ?? '';
        }

        $creditChange = null;
        if ($force === false) {
            $creditChange = $this->creditCalculator->calculateAndApply($bikeId, $userId);
        }
        $hasCreditChange = $force === false && $this->creditSystem->isEnabled() && $creditChange;

        $this->historyRepository->addItem(
            $userId,
            $bikeId,
            $force ? Action::FORCE_RETURN : Action::RETURN,
            (string)$standId,
            $pairActionId,
        );

        $this->eventDispatcher->dispatch(
            new BikeReturnEvent($bikeId, $standData['standName'], $userId, $force, $userNote)
        );

        return $this->success(
            'bike.return.success',
            [
                'bikeNumber' => $bikeId,
                'standName' => $stand,
                'currentCode' => $currentCode,
                'hasNote' => $note !== '' ? 'true' : 'false',
                'note' => $note,
                'hasCreditChange' => $hasCreditChange ? 'true' : 'false',
                'creditChange' => $creditChange ?? 0,
                'creditCurrency' => $this->creditSystem->getCreditCurrency(),
            ]
        );
    }

    public function revertBike(int $userId, int $bikeId): RentSystemResult
    {
        $bike = $this->bikeRepository->findItem($bikeId);
        $previousOwnerId = !empty($bike) ? ((int)($bike['userId'] ?? 0) ?: null) : null;
        if ($previousOwnerId === null) {
            return $this->error('bike.revert.error.not_rented', ['bikeNumber' => $bikeId]);
        }

        $lastReturn = $this->historyRepository->findLastReturnStand($bikeId);
        $code = $this->historyRepository->findLastRentCode($bikeId);

        if ($lastReturn && $code) {
            $standId = $lastReturn['standId'];
            $stand = $lastReturn['standName'];
            $cancelledRentId = $this->historyRepository->findCurrentRentId($bikeId, $previousOwnerId);

            $this->bikeRepository->revertToStand($bikeId, $standId, $code);

            $this->historyRepository->addItem(
                $userId,
                $bikeId,
                Action::REVERT,
                sprintf('%s|%s', $standId, $code),
                $cancelledRentId,
            );
            $this->historyRepository->addItem(
                $userId,
                $bikeId,
                Action::RENT,
                $code,
            );
            $this->historyRepository->addItem(
                $userId,
                $bikeId,
                Action::RETURN,
                (string)$standId,
            );

            $this->eventDispatcher->dispatch(
                new BikeRevertEvent($bikeId, $userId, $previousOwnerId)
            );

            return $this->success(
                'bike.revert.success',
                ['bikeNumber' => $bikeId, 'standName' => $stand, 'code' => $code]
            );
        }

        return $this->error('bike.revert.error.no_stand_or_code', ['bikeNumber' => $bikeId]);
    }

    abstract public static function getType(): RentSystemType;

    protected function success(string $code, array $params = []): RentSystemResult
    {
        return new RentSystemResult(false, $code, static::getType(), $params);
    }

    protected function error(string $code, array $params = []): RentSystemResult
    {
        return new RentSystemResult(true, $code, static::getType(), $params);
    }
}
