<?php

declare(strict_types=1);

namespace BikeShare\App\Security;

use BikeShare\Db\DbInterface;
use Symfony\Component\Security\Core\Authentication\RememberMe\PersistentToken;
use Symfony\Component\Security\Core\Authentication\RememberMe\PersistentTokenInterface;
use Symfony\Component\Security\Core\Authentication\RememberMe\TokenProviderInterface;
use Symfony\Component\Security\Core\Exception\TokenNotFoundException;

class TokenProvider implements TokenProviderInterface
{
    public function __construct(private readonly DbInterface $db)
    {
    }

    public function loadTokenBySeries(string $series): PersistentTokenInterface
    {
        $row = $this->db->query(
            'SELECT * FROM remember_me_token WHERE series = :series',
            ['series' => $series]
        )->fetchAssoc();
        if ($row === null) {
            throw new TokenNotFoundException('No token found.');
        }

        return new PersistentToken(
            $row['class'],
            $row['username'],
            $row['series'],
            $row['value'],
            new \DateTime($row['lastUsed'])
        );
    }

    /**
     * {@inheritdoc}
     */
    public function updateToken(string $series, string $tokenValue, \DateTimeInterface $lastUsed): void
    {
        $this->db->query(
            'UPDATE remember_me_token SET value = :value, lastUsed = :lastUsed WHERE series = :series',
            [
                'value' => $tokenValue,
                'lastUsed' => $lastUsed->format('Y-m-d H:i:s'),
                'series' => $series,
            ]
        );
    }

    /**
     * {@inheritdoc}
     */
    public function deleteTokenBySeries(string $series): void
    {
        $this->db->query(
            'DELETE FROM remember_me_token WHERE series= :series',
            ['series' => $series]
        );
    }

    /**
     * {@inheritdoc}
     */
    public function createNewToken(PersistentTokenInterface $token): void
    {
        $this->db->query(
            'INSERT INTO remember_me_token (class, username, series, value, lastUsed) 
             VALUES (:class, :username, :series, :value, :lastUsed)',
            [
                'class' => $token->getClass(),
                'username' => $token->getUserIdentifier(),
                'series' => $token->getSeries(),
                'value' => $token->getTokenValue(),
                'lastUsed' => $token->getLastUsed()->format('Y-m-d H:i:s'),
            ]
        );
    }
}
