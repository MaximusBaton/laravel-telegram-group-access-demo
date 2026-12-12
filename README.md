# Telegram Group Access Bot — Laravel demo

A Telegram bot that manages access to a private group: who gets in, for how long, and what happens when access ends — with a Laravel admin panel.

![The bot and the group in the built-in simulator](docs/images/simulator.png)

![Members in the admin panel](docs/images/admin-members.png)

> **This is a demo, not a client project.** The group and its members are made up.
> The demo runs on a built-in Telegram simulator. The client for the real Telegram Bot API is written
> against the official documentation and covered by tests with stubbed responses; this demo has not
> been run against live Telegram.

## How it works

A club, course or service has a private Telegram group. The group owner gives people access for a set time.

1. The admin creates access codes in the admin panel, or an external system (a shop, a CRM) asks the API for a personal link.
2. The person opens the link or sends the code to the bot. The bot activates access and replies with a **Join the group** button.
3. The button sends a join request. The bot approves it only for people with valid access, so a forwarded link is useless.
4. Three days and one day before the end, the bot sends a reminder.
5. When access ends, the bot removes the person from the group and tells them. A new code brings them back.
6. A new code while access is still active extends it from the current end date, not from today.

Bot commands: `/start`, `/status` (until when, and the link to the group), `/help`. The bot never answers in the group itself.

## Try it yourself

You need Docker with Compose. No Telegram account or bot token is needed: the demo runs in fake mode.
The first build takes a few minutes: Docker downloads PHP and MySQL and installs the dependencies.

```bash
git clone https://github.com/MaximusBaton/laravel-telegram-group-access-demo.git
cd laravel-telegram-group-access-demo
cp .env.example .env
docker compose build
docker compose run --rm app composer install
docker compose run --rm app php artisan key:generate
docker compose run --rm app php artisan migrate --seed
docker compose up -d
```

On Linux, if your user ID is not 1000, add `UID=` and `GID=` lines with the output of `id -u` and `id -g` to `.env` before `docker compose build`.

Open http://localhost:8000. It has two links:

- **Simulator** — no login. On the left, a chat with the bot as Anna, Alex or Maria; on the right, the private group.
- **Admin panel** — log in as `admin@example.com` with the password `password`.

In the simulator, follow the **Try this** steps at the top:

1. As Anna, tap **Open link with DEMO-JOIN-30**.
2. Tap **Join the group** in the bot's reply.
3. Switch to Alex and tap **Try Anna's invite link**: the bot declines.
4. Back as Anna, tap **Expire now**: the bot removes her and tells her.
5. Tap **Open link with DEMO-RETURN-30**, then **Join the group** again.

`DEMO-JOIN-30` and `DEMO-RETURN-30` are single-use 30-day codes. **Reset simulation** puts Anna, Alex, Maria and both codes back to the start.

> **Not for a public server.** Fake mode, the simulator and the demo data are for trying the demo on your
> own machine: the admin password and the demo codes are published in this README. The ports are bound to
> 127.0.0.1 only. For a real bot, see [Going live](#going-live).

## What it handles

These are the places where simple bots usually break. Each one has tests.

- **A forwarded invite link is useless.** Someone without access who asks to join is declined, and it is logged. — [JoinRequestTest](tests/Feature/Bot/JoinRequestTest.php)
- **Two people use the same single-use code at the same moment.** Only one of them gets access. — [CodeRedemptionTest](tests/Feature/Bot/CodeRedemptionTest.php)
- **Access is renewed a second before the bot removes the person.** The bot checks again at the last moment and removes nobody. — [ScheduledTasksTest](tests/Feature/Bot/ScheduledTasksTest.php)
- **The person blocked the bot.** The reminder is marked as not delivered, without endless retries; removal at the end still works. — [ScheduledTasksTest](tests/Feature/Bot/ScheduledTasksTest.php)
- **Telegram is down while the bot removes someone.** The bot retries with pauses; if it still fails, the admin panel shows it with a **Retry removal** button, and the scheduler tries again later. — [ScheduledTasksTest](tests/Feature/Bot/ScheduledTasksTest.php)
- **Someone took the bot's admin rights away.** The admin panel says which rights to give back. — [GroupEventsTest](tests/Feature/Bot/GroupEventsTest.php)
- **The person is a group admin.** Telegram does not let a bot remove admins; the panel explains what to do instead of retrying forever. — [ScheduledTasksTest](tests/Feature/Bot/ScheduledTasksTest.php)
- **Someone was added to the group around the bot.** The admin panel marks them **Not on the list**; the admin decides whether to remove them. — [GroupEventsTest](tests/Feature/Bot/GroupEventsTest.php)

Also covered: fake webhook requests, Telegram sending the same update twice, guessing codes, rate limits (429), a person leaving on their own, a group becoming a supergroup, HTML in names, and a scheduler that ran twice or was stopped for a day.

## Admin panel

![The admin dashboard](docs/images/admin-dashboard.png)

- **Dashboard** — active members, access ending within 7 days, and people and groups that need attention.
- **Members** — search, status, end date. Give or extend access, revoke it (the bot removes the person from the group), retry a failed removal, erase personal data. The bot tells the person when an admin changes their access; if the message cannot be delivered, the admin sees it.
- **Access codes** — create a batch, see the codes once, download them as CSV, revoke.
- **Plans** — create, edit, disable.
- **Groups** — connect a group, check the bot's rights.
- **Event log** — everything that happened, filtered by member, type and date.

All times in the panel and in bot messages are UTC.

## Connect your own system

A shop, a CRM or a website can give and take away access through the API.

Create a token for it. It is shown once and stored only as a hash:

```bash
docker compose exec app php artisan api:token "My shop"
```

**Give access.** `plan` is the plan's ID from **Admin → Plans**. `external_id` is your own ID for this purchase, for example the order number.

```bash
curl -X POST http://localhost:8000/api/v1/grants \
  -H "Authorization: Bearer $TOKEN" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"external_id": "order-1001", "plan": 1}'
```

```json
{"external_id": "order-1001", "plan": {"id": 1, "name": "30 days"}, "link": "https://t.me/demo_group_access_bot?start=g..."}
```

Send the link to your customer. It opens the bot and works like a code: if the person already has access, it is extended from the current end date.

- Sending the same request again creates nothing new: the answer is `200` with the same link (the first answer is `201`).
- The same `external_id` with a different plan is refused with `409`.
- A disabled plan or invalid data: `422`. A wrong token: `401`. Limits: 60 requests a minute per token, 10 wrong tokens a minute per address (`429`).

**Take access away.**

```bash
curl -X DELETE http://localhost:8000/api/v1/grants/order-1001 \
  -H "Authorization: Bearer $TOKEN" \
  -H "Accept: application/json"
```

```json
{"external_id": "order-1001", "revoked": true}
```

What DELETE does:

- If the link has not been used yet, it stops working.
- If the link has been used, the person's access ends now, the bot removes them from the group and tells them.
- Sending the same DELETE again gives the same answer and changes nothing. An unknown `external_id` gives `404`.
- A deleted `external_id` cannot be used again (`409`): use a new one.

**If a person has several links.** A person has one access per group; each used link adds time to it. DELETE for any used link ends that access completely, including the time added by the other links. The other used links do not bring it back. A link that has not been used yet still works: it gives new access from the day it is opened.

Links are derived from the `external_id` and the app key (`APP_KEY`). If the app key changes, repeating a POST for an old `external_id` is refused with `409`.

## Payments

The demo does not take money: access is given by an admin or by an external system through the API. Telegram requires digital goods and services sold inside Telegram to be paid with Telegram Stars, and bots that take other payment methods for them can be shut down ([Telegram Bot Developer Terms, section 6.2](https://telegram.org/tos/bot-developers)). In a real project, the payment method is chosen with this rule in mind.

## Going live

1. Create a bot with [@BotFather](https://t.me/BotFather).
2. Use a private **supergroup**. The bot removes people with `unbanChatMember`, which works only in supergroups, so the admin panel does not connect a basic group.
3. Add the bot to the group as an admin with the rights **Invite users via link** and **Ban users**.
4. Set the environment in `.env`:

   | Variable | Value |
   |---|---|
   | `TELEGRAM_DRIVER` | `bot` |
   | `TELEGRAM_BOT_TOKEN` | the token from BotFather |
   | `TELEGRAM_BOT_USERNAME` | the bot's username, without `@` |
   | `TELEGRAM_WEBHOOK_SECRET` | optional: 1–256 characters `A-Z a-z 0-9 _ -`; if empty, it is derived from `APP_KEY` |
   | `APP_URL` | your public `https://` address |
   | `APP_ENV`, `APP_DEBUG` | `production`, `false` |

5. Run the migrations **without** `--seed`: the demo seeder refuses to run in `bot` mode. Create an admin. The command asks for a password:

   ```bash
   php artisan migrate
   php artisan admin:create you@example.com
   ```

6. Choose how the bot receives updates. Both use the same handler.
   - **Webhook** (needs HTTPS): `php artisan telegram:webhook set` registers `APP_URL/api/telegram/webhook` with the secret and the update types the bot needs.
   - **Long polling** (no public port needed): `docker compose --profile telegram up -d poll`.
7. Keep the queue worker and the scheduler running (the `queue` and `scheduler` services in `docker-compose.yml`).
8. In **Admin → Groups**, connect the group by its chat ID. The panel checks the bot's rights and says what is missing.

`docker-compose.yml` is made for development (`php artisan serve`). On a server, put the app behind a regular web server.

## Tests and checks

```bash
docker compose run --rm app php artisan test
docker compose run --rm app vendor/bin/phpstan analyse --memory-limit=1G
docker compose run --rm app vendor/bin/pint --test
docker compose run --rm app composer audit
```

The tests run on MySQL 8.4 in Docker, with network access forbidden. The Telegram client is tested on responses in the format from the Bot API documentation, including errors 400, 403, 429 and 5xx. GitHub Actions runs the same four checks on every push.

## Stack

Laravel 13, PHP 8.6, MySQL 8.4, Filament 5, database queue, Docker Compose. The Telegram client is a small class on Laravel's HTTP client, without third-party SDKs.
