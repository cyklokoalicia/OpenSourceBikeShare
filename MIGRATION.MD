# Migration Guide from version 1.0.0
## DB Schema Changes

```sql
ALTER TABLE `users` ADD `isNumberConfirmed` tinyint(1) NOT NULL DEFAULT '0';
ALTER TABLE `users` ADD `registrationDate` DATETIME DEFAULT NOW();
UPDATE users u
SET u.registrationDate = (
    SELECT MIN(h.time)
    FROM history h
    WHERE h.userId = u.userId
);

ALTER TABLE `history` MODIFY `action` enum('RENT','RETURN','REVERT','FORCERENT','FORCERETURN','PHONE_CONFIRM_REQUEST','PHONE_CONFIRMED','EMAIL_CONFIRMED','CREDITCHANGE','CREDIT', 'CHANGECODE') NOT NULL,

ALTER TABLE `users` ADD COLUMN userLimit INT(11) UNSIGNED NOT NULL DEFAULT 0;
UPDATE users u JOIN limits l ON u.userId = l.userId SET u.userLimit = l.userLimit;
RENAME TABLE limits TO limits_delete;
#DROP TABLE limits_delete;

CREATE TABLE `userSettings` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `userId` INT NOT NULL,
    `settings` JSON NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY (`userId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

ALTER TABLE `stands`
    ADD COLUMN `status` ENUM('active','technical','hidden','inactive') NOT NULL DEFAULT 'active' AFTER `serviceTag`;
UPDATE `stands` SET `status` = 'technical' WHERE `serviceTag` <> 0;
ALTER TABLE `stands` DROP COLUMN `serviceTag`;

ALTER TABLE `stands`
    MODIFY COLUMN `status` ENUM('active','technical','hidden','inactive','virtual') NOT NULL DEFAULT 'active';

CREATE TABLE `userClient` (
    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `userId` INT(11) UNSIGNED NOT NULL,
    `platform` ENUM('android','ios') NOT NULL,
    `version` VARCHAR(20) NOT NULL,
    `lastSeenAt` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `userId_platform` (`userId`, `platform`),
    KEY `lastSeenAt` (`lastSeenAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

ALTER TABLE `sent` MODIFY `text` varchar(2000) NOT NULL;

CREATE TABLE `passwordReset` (
  `userId` int(11) UNSIGNED NOT NULL,
  `tokenHash` char(64) NOT NULL,
  `expiresAt` datetime NOT NULL,
  PRIMARY KEY (`userId`),
  UNIQUE KEY `tokenHash` (`tokenHash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
```

## Environment Changes

Add the following to your `.env` (see `.env.dist` for the canonical default):

```
ANDROID_APP_ENABLED=true
```

Set to `false` on SMS-only or web-only deployments to skip per-request client-version
writes and hide the "Apps last seen on" section in the admin user editor.
Symfony will fail to boot if this variable is undefined.

When iOS support is added, a parallel `IOS_APP_ENABLED` variable will be introduced.

```
MESSENGER_CHATS_JSON=[]
```

Newcomers-chat invites shown on `/welcome` after the first login that follows a fresh
registration. JSON array of `{name, url}`. The messenger icon is auto-detected from the
URL host (`t.me`/`telegram.me` → Telegram, `wa.me`/`chat.whatsapp.com` → WhatsApp,
`signal.group`/`signal.me` → Signal, `invite.viber.com`/`viber.com` → Viber,
`discord.gg`/`discord.com` → Discord); unrecognized hosts fall back to a generic chat
icon. Example:

```
MESSENGER_CHATS_JSON=[{"name":"Newcomers TG","url":"https://t.me/example"}]
```

Empty array (`[]`, the default) disables the welcome redirect for new registrations.

```
TRUSTED_HOSTS='^(www\.)?example\.com$'
```

Regex of the host names the site answers to; requests for any other host get 400. Password reset and
e-mail confirmation mails carry absolute links built from the request's host, so without it a forged
`Host` header could point those links at another site. Empty or undefined accepts any host, as before.

Failed logins are now limited, on the web form and on `/api/v1/auth/token` together: 10 per phone number
and client address, and 100 per client address, in 15 minutes (an IPv6 client counts by its /64 network). **If a reverse proxy (nginx, a load balancer,
a CDN) stands in front of the application, set `TRUSTED_PROXIES`:**

```
TRUSTED_PROXIES=10.0.0.2,10.0.5.0/28
```

Comma-separated addresses or CIDR ranges of your own proxies only, as the application sees them. It then takes
the client address and protocol from their `X-Forwarded-For` and `X-Forwarded-Proto` headers. Left empty behind
a proxy, all users count as one address and share one IP limit, also for password reset requests. Listing
anything else lets clients forge their address. In particular, do not list a whole Docker range (such as
`172.16.0.0/12`, which includes the gateway) while the application port can also be reached directly, not only
through the proxy. Without a proxy leave it empty. A proxy that serves HTTPS must
send `X-Forwarded-Proto: https`; if you copied the bundled `nginx.conf`, rename its `X-Forward-Proto` header.

`SMS_CONNECTOR=textmagic` is no longer supported: the Textmagic connector was removed.
Switch to `eurosms` or `disabled`. An unknown value does not stop the app from booting;
it logs "Error creating SMS connector" and silently drops every outgoing SMS.

## Rental history pairs

`app:migrate_rental_history` links returns to their rentals, inserts missing returns and deletes invalid
rows, across the full history. Deploy the 2.0 code first and run the command on it, not before the deploy.

Reverts are linked to the rental they cancel when they are written. Run the command once after this upgrade
to link older ones.

Before the first run:

- back up the `history` table;
- look at the preview and decide whether the rules below suit your data;
- choose a quiet time, when few bikes are rented or returned. If a row changes meanwhile, the command stops
  and can be rerun.

```bash
docker compose exec web php bin/console app:migrate_rental_history --dry-run -v
docker compose exec web php bin/console app:migrate_rental_history
```

Optionally use `--bike=6` to migrate one bike; rows without a bike are then left alone.
`-v` includes event IDs, inserted rows and skip reasons.
Repeated return links are cleared only when an existing adjacent pair proves the rental
was already closed. Backward links from starts are cleared when the previous pair or
the start's own unique closing pair confirms the relationship. The summary counts both separately.
Returns pointing to a previous, already closed rental are reassigned only when the adjacent
start, holder, timestamps and references confirm the new pair. Reassignments are counted separately.
Verified legacy REVERT restoration records are reported separately and lose their rental links;
REVERT points to the canceled start when it is unambiguous. Backward links on interrupted starts
are cleared; a missing return is inserted only by the rules below. Existing pairs with reversed insertion order
are retained only when their timestamps, holder and unique references agree.
Initial returns, parked returns, unpaired REVERTs and empty service actions have distinct report categories.
Existing unique RENT/RETURN pairs from 2014, before November 12 (UTC), are normalized to FORCERETURN
when the return actor differs from the renter. Only the return's action changes for this rule;
its user, time and pairActionId remain intact. Normalizations have a separate summary counter.
Uncertain links remain unchanged. Returns that were inserted later than newer rentals are recognized by their pairs.
The command can be rerun after interruption; it does not change bike state, charges or notifications.

Missing returns are inserted and invalid rows are deleted by these rules:

1. A rental was never closed and an admin force-rented the bike: a `FORCERETURN` is inserted with the
   admin and the time of the forced rent, at the stand where the unclosed rental started.
2. The same user rented the same bike twice within 2 seconds: the first `RENT` is deleted, but only if
   nothing closes it or refers to it. The last one stays with its lock code and its return.
3. A rental was never closed and the next event is an ordinary `RENT`: a `RETURN` by the first renter is
   inserted, at the time and the stand where the next rental started.
4. A `RETURN` of bike 0, left by failed QR returns of old versions, is deleted.
5. A row of a bike with an empty action is deleted. Rows with an empty action and bike 0 stay.

Inserted times and stands are conventions, not recorded facts: nobody knows when and where the bike
was really returned. The stand of a start is its recorded `standId`, otherwise the stand of the bike's
previous return, also through several forced rents in a row. When an ordinary `RENT` follows an unclosed
rental and has no recorded stand, its stand is unknown.

Nothing is inserted when the stand or a user is unknown or the time goes backwards; with `-v` such starts
are listed as `unknown_stand`, `unknown_holder` or `time_goes_backwards`. A rental without a next rental
stays open. Rows of rules 4 and 5 that are linked to other events are not deleted.

Every deleted row is printed completely as JSON, times in UTC. Save the output: with it a row can be restored.
Run `SET time_zone = '+00:00';` in the same session before inserting it. A row with an empty action also needs
`SET sql_mode = '';` there if the server is in strict mode.

The summary has one counter per rule. A second run finds nothing to repair.
