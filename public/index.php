<?php

declare(strict_types=1);

/**
 * The front controller. Everything under the mount point arrives here.
 *
 * This is the ONLY .php file that ships to the document root; .htaccess
 * rewrites every request that is not a real file to it, and everything it
 * needs lives outside public_html entirely (docs/hosting.md).
 *
 * Since Phase 3, dispatch is guarded: every route is declared in Rerm\Routes
 * beside the guard it requires, and a path that table does not name is a 404
 * before any handler runs. tests/auth_test.php enumerates both the table and
 * the dispatch arms below, so a route cannot be added here without deciding,
 * in writing, who may reach it.
 */

$app = require locate_app_root() . '/app/bootstrap.php';

/**
 * Finds the application root, which is NOT a parent of this file on the
 * server.
 *
 * DOCUMENT_ROOT is public_html itself, so everything beside the mount
 * directory is web-reachable and app/ has to sit outside it altogether. The
 * layout is a sibling:
 *
 *     /home/reshiftmanager/rerm-app/           app/ bin/ db/ config/ var/
 *     /home/reshiftmanager/public_html/rerm/   this file
 *
 * Locally, docker mirrors that exactly rather than being convenient, so the
 * same probe answers in both places and there is nothing to configure. A plain
 * checkout served straight from public/ is the third case.
 */
function locate_app_root(): string
{
    $candidates = [];

    // An explicit answer always wins, for a layout nobody anticipated.
    $configured = getenv('RERM_APP_ROOT');
    if (is_string($configured) && $configured !== '') {
        $candidates[] = rtrim($configured, '/');
    }

    // A sibling of the document root — the server, and docker.
    $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    if (is_string($documentRoot) && $documentRoot !== '') {
        $candidates[] = dirname(rtrim($documentRoot, '/')) . '/rerm-app';
    }

    // public/ as a direct child of the checkout.
    $candidates[] = dirname(__DIR__);

    foreach ($candidates as $candidate) {
        if (is_file($candidate . '/app/bootstrap.php')) {
            return $candidate;
        }
    }

    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "The application directory was not found.\n\n"
        . "It is a SIBLING of the document root, not a parent of this file, and it holds\n"
        . "app/, bin/, db/ and config/. Set RERM_APP_ROOT if it lives somewhere else.\n\n"
        . 'Looked in: ' . implode(', ', $candidates) . "\n";
    exit(1);
}

/** Renders a view inside the shell. Views receive $app and their own data. */
function render(Rerm\App $app, string $view, string $title, array $data = [], int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');

    // Nothing here is cacheable: .htaccess already sets text/html to zero
    // seconds so a deploy is visible on the next request, and this restates it
    // for anything between the browser and LiteSpeed.
    header('Cache-Control: no-store');

    // Defence in depth for a server-rendered app with no inline scripts and no
    // third-party assets. It costs nothing and it is one fewer thing to
    // remember when the first real screen ships.
    // manifest-src since Phase 10.4: default-src 'none' blocks the manifest
    // fetch too, silently, and a manifest nobody can fetch is no manifest.
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; manifest-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');

    // Who is signed in is a property of the REQUEST, not of a route's
    // decision to mention it. The layout's nav strip (spec 8.6) belongs on
    // every screen a signed-in person can reach or on none of them, and
    // sourcing it here rather than at each of the render() calls below is
    // what stops the next route added from silently losing it — /import,
    // the longest screen in the application, had already lost it that way.
    //
    // Null on the public routes and on the 404 that fires before the session
    // starts, which is exactly what the layout tests for. A route that passes
    // its own 'user' still wins: += fills the gap, it does not overwrite.
    //
    // $actor since Phase 14.1 (spec-v2 §16): the Admin whose session this
    // really is while they are signed in as somebody else, or null. The
    // layout draws the way back from it, on every screen for the same
    // reason the nav strip is on every screen.
    global $user, $actor;
    $data += ['user' => $user, 'actor' => $actor];

    extract($data, EXTR_SKIP);

    ob_start();
    require $app->path('app/views/' . $view . '.php');
    $body = (string) ob_get_clean();

    require $app->path('app/views/layout.php');
}

/**
 * A See Other after a state change, or away from a screen the caller may not
 * see. Always through $app->url(): a Location built by hand lands on the
 * domain root, which is the landing page and RESM.
 */
function redirect(Rerm\App $app, string $path = ''): never
{
    header('Location: ' . $app->url($path), true, 303);
    exit;
}

/** The requesting address, as every throttle, token and audit row records it. */
function request_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/**
 * Post, redirect, get (Phase 10.4, spec-v2 §9.11): a handler's notices
 * become the flash and the browser is sent to the screen by GET, so a
 * reload re-reads rather than re-submits. The flash holds one notice, so
 * several are joined into one sentence in the loudest level among them —
 * "Applied. …" and its warning are one paragraph, and one "resend form
 * data?" dialog fewer on the screens that write the most rows.
 *
 * @param array<int, array{0: string, 1: string}> $notices
 */
function flash_notices(array $notices): void
{
    $joined = Rerm\View::joinNotices($notices);
    if ($joined !== null) {
        flash_set(...$joined);
    }
}

/** The one refusal every POST shares when its CSRF token is stale or absent. */
function stale_form_notice(): array
{
    return ['danger', 'That form was stale or came from somewhere else. '
        . 'Nothing was changed — reload this page and try again.'];
}

// ---------------------------------------------------------------------------
// Identity (spec 3)
// ---------------------------------------------------------------------------

/**
 * The login attempt, if this request is one.
 *
 * The refusal is one sentence and never says which half was wrong — or
 * whether the member number has an account at all. An answer that varies is
 * an oracle for walking a 6–7 digit number space that currently holds 196
 * accounts. For the same reason a member number with no account still costs
 * a bcrypt verification, so the two refusals take the same time.
 *
 * @return array{notices: array<int, array{0:string,1:string}>, member_number: string}
 */
function login_act(Rerm\App $app, Rerm\Auth\Auth $auth): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return ['notices' => [], 'member_number' => ''];
    }

    $number = trim((string) ($_POST['member_number'] ?? ''));

    if (!Rerm\Csrf::check()) {
        return ['notices' => [stale_form_notice()], 'member_number' => $number];
    }

    $password = (string) ($_POST['password'] ?? '');
    $remember = ($_POST['remember'] ?? '') === '1';
    $ip       = request_ip();

    // Both limbs (spec 3.5): this IP, and this member number from anywhere.
    // An attempt the throttle refuses is not recorded — it proved nothing
    // about the password, and counting it would hold the lockout open for as
    // long as anybody hammers.
    $throttle = Rerm\Auth\LoginThrottle::fromApp($app);
    $wait     = $throttle->retryAfter($ip, $number);
    if ($wait !== null) {
        return ['notices' => [['danger', sprintf(
            'Too many failed attempts. Wait %d second%s and try again.',
            $wait,
            $wait === 1 ? '' : 's'
        )]], 'member_number' => $number];
    }

    $passwords = Rerm\Auth\Password::fromApp($app);

    $read = $app->db()->prepare(
        'SELECT u.id, u.password_hash, u.must_change_password '
        . 'FROM app_user u INNER JOIN member m ON m.id = u.member_id '
        . 'WHERE m.member_number = :number AND u.is_active = 1'
    );
    $read->execute([':number' => $number]);
    $account = $read->fetch();

    if (!is_array($account)) {
        // No account — verify against a throwaway hash so this branch costs
        // what a wrong password costs. Derived at most once per process, and
        // of a value nobody can know; no hash is committed anywhere.
        static $decoy = null;
        $decoy ??= $passwords->hash(bin2hex(random_bytes(16)));
        $passwords->verify($password, $decoy);
    }

    if (!is_array($account) || !$passwords->verify($password, (string) $account['password_hash'])) {
        $throttle->recordFailure($ip, $number);

        return ['notices' => [['danger', 'That member number and password did not match.']],
            'member_number' => $number];
    }

    $throttle->recordSuccess($ip, $number);

    // The one moment the plaintext is legitimately in hand: bring the stored
    // hash up to the configured cost if it lags.
    if ($passwords->needsRehash((string) $account['password_hash'])) {
        $app->db()->prepare('UPDATE app_user SET password_hash = :hash WHERE id = :id')
            ->execute([':hash' => $passwords->hash($password), ':id' => (int) $account['id']]);
    }

    $auth->signIn((int) $account['id'], $remember);

    // The forced first change (spec 3.2). The redirect is a convenience; the
    // guard that actually pins every route to /password is in the dispatch
    // below, so a typed URL changes nothing. Otherwise the landing page,
    // which is the menu (Phase 14.6, spec-v2 §20.1): a sign-in lands on the
    // one screen that names every screen the account may use.
    redirect($app, (int) $account['must_change_password'] === 1 ? 'password' : '');
}

/**
 * The password change — voluntary, and the forced first one (spec 3.2).
 *
 * @return array<int, array{0:string,1:string}> notices
 */
function password_act(Rerm\App $app, Rerm\Auth\Auth $auth, Rerm\Auth\User $user): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return [];
    }
    if (!Rerm\Csrf::check()) {
        return [stale_form_notice()];
    }

    $current = (string) ($_POST['current'] ?? '');
    $new     = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['password_confirm'] ?? '');

    $passwords = Rerm\Auth\Password::fromApp($app);

    $read = $app->db()->prepare('SELECT password_hash FROM app_user WHERE id = :id');
    $read->execute([':id' => $user->id]);
    $hash = (string) $read->fetchColumn();

    if (!$passwords->verify($current, $hash)) {
        return [['danger', 'The current password did not match. Nothing was changed.']];
    }
    if ($new !== $confirm) {
        return [['danger', 'The two new passwords did not match. Nothing was changed.']];
    }
    $problem = $passwords->problemWith($new);
    if ($problem !== null) {
        return [['danger', $problem . ' Nothing was changed.']];
    }

    $app->db()->prepare(
        'UPDATE app_user SET password_hash = :hash, must_change_password = 0, '
        . 'password_changed_at = UTC_TIMESTAMP() WHERE id = :id'
    )->execute([':hash' => $passwords->hash($new), ':id' => $user->id]);

    // Every OTHER session (spec 3.2): the device standing at this form keeps
    // its login; a phone left on a bar loses its.
    Rerm\Auth\TokenStore::fromApp($app)->revokeAllFor($user->id, $auth->currentTokenId());

    $app->db()->prepare(
        'INSERT INTO audit_log (actor_user_id, action, entity, entity_id, after_json, ip) '
        . 'VALUES (:actor, :action, :entity, :entity_id, :after_json, :ip)'
    )->execute([
        ':actor'      => $user->id,
        ':action'     => Rerm\Audit\Action::PasswordChanged->value,
        ':entity'     => 'app_user',
        ':entity_id'  => (string) $user->id,
        ':after_json' => '{"other_sessions":"revoked"}',
        ':ip'         => request_ip(),
    ]);

    // Said, not assumed (Phase 10.3): the lede promised every other device
    // would be signed out, and a landing with no word about it reads as a
    // form that did nothing.
    flash_set('ok', 'Your password is changed, and every other device this account was signed in on is signed out.');
    redirect($app);
}

/**
 * The recovery request (spec 3.3).
 *
 * The response is ALWAYS the same sentence whether or not an account exists —
 * with the spec's one deliberate exception: an account with no email on file
 * is told so, because a silent success there strands an officer waiting on
 * mail that can never arrive.
 *
 * @return array{notices: array<int, array{0:string,1:string}>, sent: bool, no_email: bool, member_number: string}
 */
function forgot_act(Rerm\App $app): array
{
    $none = ['notices' => [], 'sent' => false, 'no_email' => false, 'member_number' => ''];

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return $none;
    }

    $number = trim((string) ($_POST['member_number'] ?? ''));

    if (!Rerm\Csrf::check()) {
        return ['notices' => [stale_form_notice()], 'sent' => false, 'no_email' => false,
            'member_number' => $number];
    }

    $read = $app->db()->prepare(
        'SELECT u.id, m.email, m.member_number FROM app_user u '
        . 'INNER JOIN member m ON m.id = u.member_id '
        . 'WHERE m.member_number = :number AND u.is_active = 1'
    );
    $read->execute([':number' => $number]);
    $account = $read->fetch();

    if (is_array($account)) {
        $email = trim((string) ($account['email'] ?? ''));

        if ($email === '') {
            return ['notices' => [], 'sent' => false, 'no_email' => true, 'member_number' => $number];
        }

        $resets  = Rerm\Auth\PasswordReset::fromApp($app);
        $ceiling = (int) $app->config()->get('auth.max_outstanding_resets', 3);

        // Silently stop issuing past the ceiling: the screen's answer never
        // changes, but a replayed form must not fill a household inbox.
        if ($resets->outstandingFor((int) $account['id']) < $ceiling) {
            $token   = $resets->issue((int) $account['id'], request_ip());
            $minutes = (int) $app->config()->get('auth.reset_token_minutes', 60);

            // Absolute, from configuration — never from the Host header,
            // which whoever sent the request controls.
            $host = rtrim((string) $app->config()->get('app.canonical_url', ''), '/');
            $link = $host . $app->url('reset') . '?token=' . rawurlencode($token);

            // The subject and first line NAME the member number: two inboxes
            // in this roster serve two members each, holding different
            // titles, and an unqualified email hands the wrong account to
            // whoever opens it first (docs/data-findings.md 5).
            // The email log's half of the row (Phase 14.8): why, and for
            // whom. Nobody is signed in here, so there is no actor.
            Rerm\Mail\Mailer::fromApp($app)->send(
                $email,
                Rerm\Auth\PasswordReset::emailSubject((string) $account['member_number']),
                Rerm\Auth\PasswordReset::emailBody((string) $account['member_number'], $link, $minutes),
                [
                    'purpose'           => Rerm\Mail\EmailLog::PURPOSE_PASSWORD_RESET,
                    'reason'            => 'Password reset requested for member ' . (string) $account['member_number'],
                    'recipient_user_id' => (int) $account['id'],
                ]
            );

            $app->db()->prepare(
                'INSERT INTO audit_log (actor_user_id, action, entity, entity_id, after_json, ip) '
                . 'VALUES (NULL, :action, :entity, :entity_id, :after_json, :ip)'
            )->execute([
                ':action'     => Rerm\Audit\Action::PasswordResetRequested->value,
                ':entity'     => 'app_user',
                ':entity_id'  => (string) (int) $account['id'],
                ':after_json' => '{"delivery":"per mail interlocks"}',
                ':ip'         => request_ip(),
            ]);
        }
    }

    return ['notices' => [], 'sent' => true, 'no_email' => false, 'member_number' => $number];
}

/**
 * The emailed link (spec 3.3): render the form on GET, spend the token on
 * POST. Spending is a compare-and-swap in PasswordReset::consume(), so the
 * same link submitted twice changes exactly one password.
 *
 * @return array{notices: array<int, array{0:string,1:string}>, token: ?string, member_number: string, done: bool}
 */
function reset_act(Rerm\App $app): array
{
    $resets = Rerm\Auth\PasswordReset::fromApp($app);

    $supplied = $_SERVER['REQUEST_METHOD'] === 'POST'
        ? ($_POST['token'] ?? '')
        : ($_GET['token'] ?? '');
    $supplied = is_string($supplied) ? $supplied : '';

    $row = $supplied === '' ? null : $resets->validate($supplied);
    if ($row === null) {
        return ['notices' => [], 'token' => null, 'member_number' => '', 'done' => false];
    }

    $read = $app->db()->prepare(
        'SELECT m.member_number FROM app_user u INNER JOIN member m ON m.id = u.member_id '
        . 'WHERE u.id = :id'
    );
    $read->execute([':id' => (int) $row['user_id']]);
    $memberNumber = (string) $read->fetchColumn();

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return ['notices' => [], 'token' => $supplied, 'member_number' => $memberNumber, 'done' => false];
    }

    if (!Rerm\Csrf::check()) {
        return ['notices' => [stale_form_notice()], 'token' => $supplied,
            'member_number' => $memberNumber, 'done' => false];
    }

    $new     = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['password_confirm'] ?? '');

    $passwords = Rerm\Auth\Password::fromApp($app);
    if ($new !== $confirm) {
        return ['notices' => [['danger', 'The two passwords did not match. Nothing was changed.']],
            'token' => $supplied, 'member_number' => $memberNumber, 'done' => false];
    }
    $problem = $passwords->problemWith($new);
    if ($problem !== null) {
        return ['notices' => [['danger', $problem . ' Nothing was changed.']],
            'token' => $supplied, 'member_number' => $memberNumber, 'done' => false];
    }

    if (!$resets->consume((int) $row['id'])) {
        // Lost a race with another submission of the same link.
        return ['notices' => [], 'token' => null, 'member_number' => '', 'done' => false];
    }

    $app->db()->prepare(
        'UPDATE app_user SET password_hash = :hash, must_change_password = 0, '
        . 'password_changed_at = UTC_TIMESTAMP() WHERE id = :id'
    )->execute([':hash' => $passwords->hash($new), ':id' => (int) $row['user_id']]);

    // ALL sessions, not all-but-one: none of them is the person standing at
    // this form, and if the reset was hostile they are exactly what must die.
    Rerm\Auth\TokenStore::fromApp($app)->revokeAllFor((int) $row['user_id']);

    $app->db()->prepare(
        'INSERT INTO audit_log (actor_user_id, action, entity, entity_id, after_json, ip) '
        . 'VALUES (NULL, :action, :entity, :entity_id, :after_json, :ip)'
    )->execute([
        ':action'     => Rerm\Audit\Action::PasswordResetCompleted->value,
        ':entity'     => 'app_user',
        ':entity_id'  => (string) (int) $row['user_id'],
        ':after_json' => '{"all_sessions":"revoked"}',
        ':ip'         => request_ip(),
    ]);

    return ['notices' => [], 'token' => $supplied, 'member_number' => $memberNumber, 'done' => true];
}

// ---------------------------------------------------------------------------
// /status
// ---------------------------------------------------------------------------

/**
 * Is the caller allowed to see /status?
 *
 * Constant-time, and a missing key means the route does not exist rather than
 * that it exists and was refused. app.status_key ships null, so a fresh deploy
 * has no health check until somebody configures one in config.local.php.
 */
function status_permitted(Rerm\App $app): bool
{
    if ($app->debug()) {
        return true;
    }

    $configured = $app->config()->get('app.status_key', null);
    if (!is_string($configured) || $configured === '') {
        return false;
    }

    $supplied = $_GET['key'] ?? '';

    return is_string($supplied) && hash_equals($configured, $supplied);
}

/** Everything /status reports, gathered without letting one failure hide the rest. */
function status_checks(Rerm\App $app): array
{
    $config = $app->config();

    $checks = [
        'generated_at'            => Rerm\App::now(),
        // The same string the footer of every screen shows. It is here for
        // the case the footer cannot answer: the deploy landed but the page
        // will not render, and the health check is the only thing left that
        // can say which build is on the server.
        'app_version'             => $app->version(),
        'php_matches_production'  => str_starts_with(PHP_VERSION, '8.2.'),
        'document_root'           => (string) ($_SERVER['DOCUMENT_ROOT'] ?? 'unknown'),
        'db_host'                 => (string) $config->get('db.host'),
        'db_name'                 => (string) $config->get('db.name'),
        'db_connected'            => false,
        'db_version'              => '',
        'db_time_zone'            => '',
        'db_error'                => '',
        'migrations_applied'      => 0,
        'migrations_pending'      => [],
        'migrations_broken'       => [],
        'mail_can_deliver'        => $config->get('mail.enabled') === true
                                     && $config->get('mail.transport') === 'send',
        'mail_transport'          => (string) $config->get('mail.transport'),
        'mail_allowlist'          => count((array) $config->get('mail.allowed_recipients', [])),
        // The envelope sender a real send is handed (the Return-Path), or
        // blank when mail.from_address is not one plain address and mail()
        // would fall back to the account's default — the state the first
        // live send was found in (docs/hosting.md).
        'mail_envelope'           => Rerm\Mail\Mailer::fromApp($app)->envelopeFrom(),
        'writable'                => [],
    ];

    foreach (['var', 'var/sessions', 'var/imports', 'var/mail'] as $relative) {
        $checks['writable'][$relative] = is_dir($app->path($relative))
            && is_writable($app->path($relative));
    }

    try {
        $pdo = $app->db();
        $checks['db_connected'] = true;
        $checks['db_version']   = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $checks['db_time_zone'] = (string) $pdo->query('SELECT @@session.time_zone')->fetchColumn();

        foreach ($app->migrator()->status() as $migration) {
            match ($migration['state']) {
                'applied' => $checks['migrations_applied']++,
                'pending' => $checks['migrations_pending'][] = $migration['filename'],
                default   => $checks['migrations_broken'][] = $migration['state']
                             . ' ' . $migration['filename'],
            };
        }
    } catch (Throwable $e) {
        // The database being unreachable is the single most likely reason
        // somebody is reading this page, so it renders rather than throws.
        $checks['db_error'] = $e->getMessage();
    }

    return $checks;
}

// ---------------------------------------------------------------------------
// /setup
// ---------------------------------------------------------------------------

/**
 * The bootstrap credential, from the POST body when there is one.
 *
 * /setup is the only way to apply a migration on this host — there is no SSH
 * and no shell — so it is also the only route that can change the database.
 * That makes app.setup_key a genuine administrative credential rather than a
 * convenience, and it ships null so the route does not exist until somebody
 * deliberately creates one.
 *
 * There is no debug bypass here, unlike /status: a route that can set the
 * Admin password should be reachable one way only.
 */
function setup_key_supplied(): string
{
    $supplied = $_SERVER['REQUEST_METHOD'] === 'POST'
        ? ($_POST['key'] ?? '')
        : ($_GET['key'] ?? '');

    return is_string($supplied) ? $supplied : '';
}

function setup_permitted(Rerm\App $app): bool
{
    $configured = $app->config()->get('app.setup_key', null);
    if (!is_string($configured) || $configured === '') {
        return false;
    }

    return hash_equals($configured, setup_key_supplied());
}

/** Everything /setup needs to describe the installation. */
function setup_state(Rerm\App $app): array
{
    $config = $app->config();

    $state = [
        'db_host'             => (string) $config->get('db.host'),
        'db_name'             => (string) $config->get('db.name'),
        'db_user'             => (string) $config->get('db.user'),
        'db_connected'        => false,
        'db_version'          => '',
        'db_error'            => '',
        'migrations_applied'  => 0,
        'migrations_pending'  => [],
        'migrations_broken'   => [],
        'admin_exists'        => false,
        'admin_locked'        => true,
        'admin_member_number' => Rerm\App::MASTER_ADMIN_NUMBER,
        'min_password_length' => (int) $config->get('auth.min_password_length'),
    ];

    try {
        $pdo = $app->db();
        $state['db_connected'] = true;
        $state['db_version']   = (string) $pdo->query('SELECT VERSION()')->fetchColumn();

        foreach ($app->migrator()->status() as $migration) {
            match ($migration['state']) {
                'applied' => $state['migrations_applied']++,
                'pending' => $state['migrations_pending'][] = $migration['filename'],
                default   => $state['migrations_broken'][] = $migration['state']
                             . ' ' . $migration['filename'],
            };
        }

        $hash = master_admin_hash($app);
        if ($hash !== null) {
            $state['admin_exists'] = true;
            // Locked means the shipped sentinel: not a hash of anything, so
            // password_verify() refuses every input including the sentinel.
            $state['admin_locked'] = password_get_info($hash)['algo'] === null;
        }
    } catch (Throwable $e) {
        $state['db_error'] = $e->getMessage();
    }

    return $state;
}

/** The master administrator's stored hash, or null when the row is not there yet. */
function master_admin_hash(Rerm\App $app): ?string
{
    $read = $app->db()->prepare(
        'SELECT u.password_hash FROM app_user u '
        . 'INNER JOIN member m ON m.id = u.member_id '
        . 'WHERE m.member_number = :number'
    );
    $read->execute([':number' => Rerm\App::MASTER_ADMIN_NUMBER]);

    $hash = $read->fetchColumn();

    return is_string($hash) ? $hash : null;
}

/**
 * Applies the migrations, or sets the administrator password.
 *
 * Only on POST, and only with the key in the request BODY — so the credential
 * that performs a mutation never travels in a URL, where it would reach the
 * access log and any Referer header.
 *
 * @return array<int, array{0: string, 1: string}> notices
 */
function setup_act(Rerm\App $app): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return [];
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'migrate') {
        try {
            $applied = $app->migrator()->migrate();

            return $applied === []
                ? [['warn', 'Nothing was pending; the schema was already up to date.']]
                : [['ok', 'Applied ' . implode(', ', $applied) . '.']];
        } catch (Throwable $e) {
            return [['danger', 'Migration failed: ' . $e->getMessage()]];
        }
    }

    if ($action === 'set-password') {
        return [setup_set_admin_password($app)];
    }

    return [];
}

/** @return array{0: string, 1: string} */
function setup_set_admin_password(Rerm\App $app): array
{
    $config    = $app->config();
    $password  = (string) ($_POST['password'] ?? '');
    $confirm   = (string) ($_POST['password_confirm'] ?? '');
    $minimum   = (int) $config->get('auth.min_password_length');

    if ($password !== $confirm) {
        return ['danger', 'The two passwords did not match. Nothing was changed.'];
    }
    if (strlen($password) < $minimum) {
        return ['danger', "The password must be at least {$minimum} characters. Nothing was changed."];
    }
    if ($password === (string) $config->get('auth.default_password')) {
        return ['danger', 'That is the shipped placeholder password. Choose another one.'];
    }

    try {
        $pdo = $app->db();

        if (master_admin_hash($app) === null) {
            return ['danger', 'The master administrator does not exist yet — apply the migrations first.'];
        }

        $hash = password_hash(
            $password,
            (string) $config->get('auth.password_algo'),
            ['cost' => (int) $config->get('auth.password_cost')]
        );

        $update = $pdo->prepare(
            'UPDATE app_user u '
            . 'INNER JOIN member m ON m.id = u.member_id '
            . 'SET u.password_hash = :hash, '
            . '    u.must_change_password = 0, '
            . '    u.password_changed_at = UTC_TIMESTAMP() '
            . 'WHERE m.member_number = :number'
        );
        $update->execute([':hash' => $hash, ':number' => Rerm\App::MASTER_ADMIN_NUMBER]);

        // Logged, because every credential change is. The actor is null: no
        // signed-in user did this, the setup key did, and saying so is more
        // honest than attributing it to the account it just unlocked.
        $audit = $pdo->prepare(
            'INSERT INTO audit_log (actor_user_id, action, entity, entity_id, after_json, ip) '
            . 'VALUES (NULL, :action, :entity, :entity_id, :after_json, :ip)'
        );
        $audit->execute([
            ':action'     => Rerm\Audit\Action::SetMasterPassword->value,
            ':entity'     => 'app_user',
            ':entity_id'  => Rerm\App::MASTER_ADMIN_NUMBER,
            ':after_json' => '{"source":"setup route","password":"set by an operator holding app.setup_key"}',
            ':ip'         => request_ip(),
        ]);

        return ['ok', 'The master administrator password is set. Remove setup_key from config.local.php now.'];
    } catch (Throwable $e) {
        return ['danger', 'Could not set the password: ' . $e->getMessage()];
    }
}

// ---------------------------------------------------------------------------
// View My Roster (spec 7.2) — Officer and above, through Capability::ViewRoster
// ---------------------------------------------------------------------------

/**
 * The active show year, which everything metric-, contact- and
 * assignment-related is keyed to. The schema enforces exactly one active row
 * (spec 5.2a), so a missing one means a database that was never seeded —
 * worth a sentence rather than a blank page.
 *
 * @return ?array{id: int, label: string, is_open: bool}
 */
function active_show_year(Rerm\App $app): ?array
{
    $row = $app->db()->query('SELECT id, label, is_open, ends_on FROM show_year WHERE is_active = 1')->fetch();

    return is_array($row)
        ? [
            'id'      => (int) $row['id'],
            'label'   => (string) $row['label'],
            // The write paths re-read this before writing; the screens use it
            // to say a closed year is read-only instead of offering forms
            // whose submissions would be refused.
            'is_open' => (int) $row['is_open'] === 1,
            // When it ends, for the "41 days to go" in the ledes (Phase
            // 10.3). NULL for a year nobody gave dates; the ledes then say
            // nothing about it.
            'ends_on' => $row['ends_on'] === null ? null : (string) $row['ends_on'],
        ]
        : null;
}

// ---------------------------------------------------------------------------
// My Roster Status (spec 7.1) — Officer and above, through
// Capability::ViewStatusDashboard, and the landing screen since Phase 5
// ---------------------------------------------------------------------------

/**
 * A one-request notice carried across the POST → 303 → GET boundary in the
 * session, so log-contact can confirm on the page the officer lands back on.
 * Taken exactly once: the reload after that is clean.
 *
 * @return array<int, array{0: string, 1: string}>
 */
function flash_take(): array
{
    $notice = Rerm\Session::get('flash_notice');
    Rerm\Session::forget('flash_notice');

    return is_array($notice) ? [$notice] : [];
}

function flash_set(string $kind, string $message): void
{
    Rerm\Session::set('flash_notice', [$kind, $message]);
}

/**
 * The list state a form carries so its 303 lands the officer back on the
 * exact page they acted from — whitelisted here, never echoed into a
 * Location header raw.
 *
 * One helper rather than one per screen (Phase 6): each allowed key names
 * what may travel, either as the list of values it may hold, as
 * ['int' => n] for a number that travels only when it exceeds n, or — since
 * Phase 7 — as ['ints' => n] for a LIST of such numbers, which is what
 * spec 7.2's team[] filter is and what the Committee Dashboard's drill-down
 * hands to spec 7.1. Everything else in the input is dropped, a key not in
 * the list included, so a crafted `return` cannot smuggle a parameter into
 * the redirect.
 *
 * @param array<string, mixed> $input
 * @param array<string, mixed> $allowed
 */
function return_query(array $input, array $allowed): string
{
    $params = [];

    foreach ($allowed as $key => $rule) {
        $value = $input[$key] ?? null;

        if (is_array($rule) && array_key_exists('int', $rule)) {
            $number = is_scalar($value) ? (int) $value : 0;
            if ($number > (int) $rule['int']) {
                $params[$key] = $number;
            }
            continue;
        }

        if (is_array($rule) && array_key_exists('ints', $rule)) {
            // A NAMED TOKEN BESIDE THE IDS (Phase 10). `team=all` is how
            // somebody says "every team in my scope", and it has to survive
            // the redirect after a write or the officer comes back to a
            // narrower roster than the one they were working — which is the
            // silent subtraction this whole whitelist exists to prevent. The
            // token wins over any ids beside it, exactly as
            // Rerm\Roster\TeamFilter resolves the same input.
            $token  = array_key_exists('token', $rule) ? (string) $rule['token'] : null;
            $spoken = false;
            if ($token !== null) {
                foreach (is_array($value) ? $value : [$value] as $item) {
                    $spoken = $spoken || (is_string($item) && $item === $token);
                }
            }
            if ($spoken) {
                $params[$key] = $token;

                continue;
            }

            // De-duplicated and capped at 200, the same ceiling
            // RosterPage::teamIds() applies: a thousand-value query string
            // must not become a thousand-placeholder statement, and
            // max_input_vars is 1000 with silent truncation.
            $numbers = [];
            foreach ((array) $value as $item) {
                $number = is_scalar($item) ? (int) $item : 0;
                if ($number > (int) $rule['ints']) {
                    $numbers[$number] = $number;
                }
            }
            if ($numbers !== []) {
                $params[$key] = array_slice(array_values($numbers), 0, 200);
            }
            continue;
        }

        if (is_array($rule) && array_key_exists('text', $rule)) {
            // Bounded free text — a search term, which cannot be whitelisted
            // by value because its whole purpose is to be anything. What the
            // whitelist protects against is a crafted `return` smuggling an
            // extra PARAMETER into the redirect, and http_build_query below
            // already prevents that by percent-encoding & and =. So the rule
            // here is length and nothing else, and the value never reaches a
            // Location header unencoded.
            if (is_string($value) && trim($value) !== '') {
                $params[$key] = mb_substr(trim($value), 0, (int) $rule['text']);
            }
            continue;
        }

        if (is_string($value) && in_array($value, (array) $rule, true)) {
            $params[$key] = $value;
        }
    }

    $query = http_build_query($params);

    return $query === '' ? '' : '?' . $query;
}

/**
 * My Roster Status: the toggle, the filter, the page — and, since Phase 7,
 * the four drill-down filters (spec 7.3, decided 4).
 *
 * They have to travel, or logging a contact from a drilled-down view would
 * 303 back to the whole roster and the officer would lose the forty people
 * they were working. A table entry each, not new code.
 */
function dashboard_return_query(array $input): string
{
    return return_query($input, [
        'mode'     => ['mine', 'team'],
        'show'     => ['all'],
        'division' => ['int' => 0],
        // Ids, or the ALL token that means every team in the caller's scope.
        'team'     => ['ints' => 0, 'token' => Rerm\Roster\TeamFilter::ALL],
        'contact'  => ['never'],
        'assigned' => ['none'],
        // Rookies only (Phase 15.1): the Committee Dashboard's Rookies figure.
        'rookie'   => ['yes'],
        // The search term (Phase 10.2), bounded like Designate Users' own.
        'q'        => ['text' => 120],
        // The requirement filter (Phase 15): a scored metric, or a group.
        'open'     => array_merge(
            array_map(static fn (Rerm\Roster\Metric $m): string => $m->value, Rerm\Roster\Metric::scored()),
            array_map(static fn (Rerm\Roster\MetricGroup $g): string => $g->value, Rerm\Roster\MetricGroup::cases())
        ),
        'page'     => ['int' => 1],
        'size'     => ['int' => 0],
    ]);
}

/**
 * View My Roster: the search, the team filter, the sort and the page
 * (spec 7.2) — what its log-contact sheet carries so the 303 after a write
 * lands the officer back on the row they found (Phase 10.2). The sort keys
 * are RosterPage's own whitelist, spelled a second time here on purpose:
 * this table is what may travel, and a key it does not name is dropped.
 *
 * No `log`: the sheet that was just submitted must not come back open.
 */
function roster_return_query(array $input): string
{
    return return_query($input, [
        'q'    => ['text' => 120],
        'team' => ['ints' => 0],
        'sort' => ['name', 'team', 'contact', 'number'],
        'dir'  => ['desc'],
        'page' => ['int' => 1],
        'size' => ['int' => 0],
    ]);
}

/**
 * Assign Officers: the team, the bucket and the page (spec 7.4).
 *
 * `sel` is deliberately absent. It is a render hint that pre-ticks rows, and
 * carrying it back would re-tick a selection that has just been acted on.
 */
function assign_return_query(array $input): string
{
    return return_query($input, [
        'team'   => ['int' => 0],
        'bucket' => Rerm\Roster\AssignPage::BUCKETS,
        'page'   => ['int' => 1],
        'size'   => ['int' => 0],
    ]);
}

/** Renders My Roster Status — the 'dashboard' route, and the landing page. */
function dashboard_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    $year = active_show_year($app);
    if ($year === null) {
        render($app, 'not-found', 'No show year is active', ['reason' => 'no_year'], 404);

        return;
    }

    render($app, 'dashboard', 'My Roster Status', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'    => true,
        'user'    => $user,
        'year'    => $year,
        'notices' => flash_take(),
        // 'statusPage', not 'status': render() extracts with EXTR_SKIP and
        // its own int $status parameter would win that collision.
        'statusPage' => Rerm\Roster\StatusPage::fromApp($app)->page($user, $year['id'], $_GET),
    ]);
}

/**
 * The log-contact POST (spec 7.1, decided 2): CSRF, then the write through
 * Rerm\Roster\LogContact — which re-checks Access::allows() with a Subject
 * per member — then a 303 back to the same filtered page. The one outcome
 * that is not a redirect is not_found: an out-of-scope or non-existent
 * member gets the same 404 a typed URL would, because this application does
 * not discuss what exists with people who cannot see it.
 *
 * Since Phase 10.2 the sheet is on two screens, and `screen` says which one
 * to come back to: 'roster' for View My Roster, anything else — including
 * nothing, which is what every older form says — for My Roster Status. The
 * write is the same either way; only the return differs, and each screen's
 * own whitelist decides what travels.
 */
function log_contact_act(Rerm\App $app, Rerm\Auth\User $user): never
{
    // The form carries its list state as ONE hidden query string (fifty
    // forms a page — one field beats four); parsed here and then whitelisted
    // like any other input.
    $state = [];
    parse_str(is_string($_POST['return'] ?? null) ? $_POST['return'] : '', $state);

    $screen = in_array($_POST['screen'] ?? '', ['roster', 'member'], true) ? (string) $_POST['screen'] : 'dashboard';
    $return = match ($screen) {
        'roster' => 'roster' . roster_return_query($state),
        // The member card (Phase 10.4): back to the same card, which reads
        // the fresh history and lands on the flash.
        'member' => 'member' . member_return_query($state),
        default  => 'dashboard' . dashboard_return_query($state),
    };

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        redirect($app, $screen);
    }

    if (!Rerm\Csrf::check()) {
        flash_set(...stale_form_notice());
        redirect($app, $return);
    }

    $result  = Rerm\Roster\LogContact::fromApp($app)->log($user, $_POST);
    $outcome = $result['outcome'];

    // An if-chain, not a switch: tests/auth_test.php reads every `case '…':`
    // in this file as a route label, and these outcomes are not routes.
    if ($outcome === 'logged') {
        $message = 'Contact with ' . $result['member_name'] . ' is logged.';
        if ($result['progress_changes'] > 0) {
            $message .= sprintf(
                ' %d progress status%s updated.',
                $result['progress_changes'],
                $result['progress_changes'] === 1 ? '' : 'es'
            );
        }
        flash_set('ok', $message);
        // Anchored to the row (Phase 10.3): the tbody every roster row
        // carries is id="m<member id>", so the officer lands where they were.
        redirect($app, $return . '#m' . (int) $result['member_id']);
    }

    if ($outcome === 'year_closed') {
        flash_set('danger', 'This show year is closed and read-only. Nothing was logged.');
        redirect($app, $return);
    }

    if ($outcome === 'bad_type') {
        flash_set('danger', 'Choose how the contact happened. Nothing was logged.');
        redirect($app, $return);
    }

    // no_year, not_found: an out-of-scope or non-existent member gets the
    // same 404 a typed URL would.
    render($app, 'not-found', 'Not found', [], 404);
    exit;
}

// ---------------------------------------------------------------------------
// Dropped Members (Phase 8.5) — Officer and above, through
// Capability::ViewRoster. READ-ONLY: the rows come through
// ScopedQuery::droppedForUser(), which is the ordinary scope predicate over
// the population every other read hides. No POST, no CSRF, nothing to write.
// ---------------------------------------------------------------------------

/**
 * The screens a member card can be opened FROM, and what the way back is
 * called (Phase 10.4). A whitelist: the value lands in a link.
 *
 * @return array<string, array{0: string, 1: string}> from => [route, word]
 */
function member_from(): array
{
    return [
        'dashboard' => ['dashboard', 'My Roster Status'],
        'roster'    => ['roster', 'View My Roster'],
        'dropped'   => ['dropped', 'Dropped Members'],
        'assign'    => ['assign', 'Assign Officers'],
        'designate' => ['designate', 'Designate Users'],
        // A line of a kept form (Phase 11): back is the form's own id.
        'rcf'       => ['rcf', 'the Roster Change Form'],
        // A row of a looked-up list (Phase 12): back is the numbers, so the
        // list is drawn again by the GET the route also answers.
        'lookup'    => ['lookup', 'Look Up Members'],
        // A line of the change table on Track RCFs (Phase 13): back is the
        // search, the Open / Fulfilled / All choice and the page.
        'rcfs'      => ['rcfs', 'Track RCFs'],
        // The three screens of the RCF entry workflow (Phase 14): a member
        // named on an entry links to their card; the way back is the screen.
        'rcf-entries'     => ['rcf-entries', 'Create RCF Requests'],
        'rcf-approvals'   => ['rcf-approvals', 'Approve RCF Requests'],
        'rcf-consolidate' => ['rcf-consolidate', 'Export Approved Requests to RCF Forms'],
    ];
}

/**
 * What the member card's log-contact form carries back: the id, where the
 * card was opened from, and that screen's own list state — `back`, a
 * bounded string the list built and the card hands back unread. It is
 * re-whitelisted by the LIST's own rules (dashboard_return_query,
 * roster_return_query) before it becomes a link, never echoed as it came.
 */
function member_return_query(array $input): string
{
    return return_query($input, [
        'id'   => ['int' => 0],
        'from' => array_keys(member_from()),
        'back' => ['text' => 400],
    ]);
}

/**
 * The way back from a member card (Phase 10.4): the screen it was opened
 * from, with that screen's list state re-applied through that screen's own
 * whitelist. A drill-down's forty people, a search term, a page — all of
 * it survives the trip to the card and back, for the reason every link on
 * My Roster Status carries them: losing a filter is losing the people the
 * officer came to work.
 *
 * @return array{0: string, 1: string} the URL path with its query, and the word
 */
function member_back(string $from, string $back): array
{
    $screens = member_from();
    if (!isset($screens[$from])) {
        return ['', ''];
    }
    [$route, $word] = $screens[$from];

    $state = [];
    parse_str($back, $state);

    $query = match ($route) {
        'dashboard' => dashboard_return_query($state),
        'roster'    => roster_return_query($state),
        'rcf'       => return_query($state, ['id' => ['int' => 0]]),
        'lookup'    => return_query($state, ['numbers' => ['text' => 400]]),
        'rcfs'      => return_query($state, [
            'member' => ['text' => 120],
            'lines'  => array_keys(Rerm\Forms\RcfTracking::SHOW),
            'lpage'  => ['int' => 1],
            'page'   => ['int' => 1],
        ]),
        default     => '',
    };

    return [$route . $query, $word];
}

/** Renders one member's card (Phase 10.4, spec-v2 §9.1). */
function member_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    $year = active_show_year($app);
    if ($year === null) {
        render($app, 'not-found', 'No show year is active', ['reason' => 'no_year'], 404);

        return;
    }

    $member = Rerm\Roster\MemberPage::fromApp($app)->page($user, $year['id'], (int) ($_GET['id'] ?? 0));
    if ($member === null) {
        // Out of scope, purged or nonexistent: the same 404 a typed URL gets.
        render($app, 'not-found', 'Not found', [], 404);

        return;
    }

    $from = is_string($_GET['from'] ?? null) && isset(member_from()[$_GET['from']]) ? $_GET['from'] : '';
    $back = is_string($_GET['back'] ?? null) ? mb_substr($_GET['back'], 0, 400) : '';
    [$backPath, $backWord] = member_back($from, $back);

    render($app, 'member', $member['display_name'], [
        // A single-member screen: the narrow column (spec 8.2).
        'wide'     => false,
        'user'     => $user,
        'year'     => $year,
        'notices'  => flash_take(),
        'member'   => $member,
        'from'     => $from,
        'back'     => $back,
        'backPath' => $backPath,
        'backWord' => $backWord,
    ]);
}

/** Renders Dropped Members — who fell off the roster, in the caller's scope. */
function dropped_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    $year = active_show_year($app);
    if ($year === null) {
        render($app, 'not-found', 'No show year is active', ['reason' => 'no_year'], 404);

        return;
    }

    render($app, 'dropped', 'Dropped Members', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'    => true,
        'user'    => $user,
        'year'    => $year,
        'dropped' => Rerm\Roster\DroppedPage::fromApp($app)->page($user, $year['id'], $_GET),
    ]);
}

// ---------------------------------------------------------------------------
// Committee Dashboard (spec 7.3) — Senior Officer and above, through
// Capability::ViewCommitteeDashboard. READ-ONLY: no POST, no CSRF check and
// no Access::allows() per member, because nothing on it writes. The route
// guard and ScopedQuery are still not optional.
// ---------------------------------------------------------------------------

/** Renders the Committee Dashboard — the roll-up by division, area and team. */
function committee_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    $year = active_show_year($app);
    if ($year === null) {
        render($app, 'not-found', 'No show year is active', ['reason' => 'no_year'], 404);

        return;
    }

    render($app, 'committee', 'Committee Dashboard', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'      => true,
        'user'      => $user,
        'year'      => $year,
        'committee' => Rerm\Roster\CommitteePage::fromApp($app)->page($user, $year['id'], $_GET),
    ]);
}

// ---------------------------------------------------------------------------
// Assign Officers (spec 7.4) — Officer and above, through
// Capability::AssignOfficers. One route, both verbs: the form posts back to
// the screen it came from and 303s to the same team, bucket and page.
// ---------------------------------------------------------------------------

/** Renders Assign Officers — the team picker, or one team's four buckets. */
function assign_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    $year = active_show_year($app);
    if ($year === null) {
        render($app, 'not-found', 'No show year is active', ['reason' => 'no_year'], 404);

        return;
    }

    render($app, 'assign', 'Assign Officers', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'    => true,
        'user'    => $user,
        'year'    => $year,
        'notices' => flash_take(),
        'assign'  => Rerm\Roster\AssignPage::fromApp($app)->page($user, $year['id'], $_GET),
    ]);
}

/**
 * What the officer is told about a bulk write, in one sentence plus whatever
 * the action could not do. Everything that was skipped is named — the count
 * is never left to be inferred from a list that got shorter (decided 2).
 *
 * @param array<string, mixed> $result
 * @return array{0: string, 1: string} flash kind, message
 */
function assign_notice(array $result, int $maxOfficers): array
{
    $outcome = $result['outcome'];
    $plural  = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);

    // refused_all shares this path: it IS a write that changed nothing, and
    // the clauses below say precisely why — "on another team" and "not in
    // your roster" are different facts and must not read as the same one.
    if ($outcome === 'assigned' || $outcome === 'removed' || $outcome === 'refused_all') {
        $parts = [];

        // The lead clause states what LANDED. When nothing did, it says so
        // in those words rather than reporting "Assigned 0 members" and
        // leaving the reason to the sentence after it.
        if ($outcome !== 'removed') {
            $parts[] = (int) $result['assigned'] === 0
                ? sprintf('Nothing was assigned to %s.', $result['officer_name'])
                : sprintf(
                    'Assigned %s to %s — now %s.',
                    $plural((int) $result['assigned'], 'member', 'members'),
                    $result['officer_name'],
                    $plural((int) $result['officer_load'], 'member assigned', 'members assigned')
                );
        } elseif ((int) $result['removed'] === 0) {
            $parts[] = 'Nothing was removed.';
        } else {
            $parts[] = $result['officer_name'] === ''
                ? sprintf('Removed %s.', $plural((int) $result['removed'], 'assignment', 'assignments'))
                : sprintf(
                    'Removed %s to %s — now %s.',
                    $plural((int) $result['removed'], 'assignment', 'assignments'),
                    $result['officer_name'],
                    $plural((int) $result['officer_load'], 'member assigned', 'members assigned')
                );
        }

        if ((int) $result['repointed'] > 0) {
            $parts[] = sprintf(
                'Cleared %s to an officer who is no longer eligible.',
                $plural((int) $result['repointed'], 'assignment', 'assignments')
            );
        }
        if ((int) $result['already'] > 0) {
            $parts[] = sprintf(
                '%s already had them.',
                $plural((int) $result['already'], 'member', 'members')
            );
        }
        if ($result['at_cap'] !== []) {
            // By name and count, never a silent trim: the officers they
            // already hold are the reason, so they are named too.
            $named = array_map(
                static fn (array $m): string => $m['name'] . ' (' . implode(', ', $m['officers']) . ')',
                array_slice($result['at_cap'], 0, 3)
            );
            $more  = count($result['at_cap']) - count($named);
            $parts[] = sprintf(
                'Skipped %s already at the %d-officer limit: %s%s.',
                $plural(count($result['at_cap']), 'member', 'members'),
                $maxOfficers,
                implode('; ', $named),
                $more > 0 ? sprintf(' and %d more', $more) : ''
            );
        }
        if ((int) $result['cross_team'] > 0) {
            $parts[] = sprintf(
                'Skipped %s on another team — assignment is same-team only.',
                $plural((int) $result['cross_team'], 'member', 'members')
            );
        }
        if ((int) $result['refused'] > 0) {
            $parts[] = sprintf(
                'Skipped %s that are not in your roster.',
                $plural((int) $result['refused'], 'member', 'members')
            );
        }

        $changed = (int) $result['assigned'] + (int) $result['removed'] + (int) $result['repointed'];

        return [$changed > 0 ? 'ok' : 'warn', implode(' ', $parts)];
    }

    if ($outcome === 'year_closed') {
        return ['danger', 'This show year is closed and read-only. Nothing was changed.'];
    }
    if ($outcome === 'bad_officer') {
        return ['danger', 'Choose an officer from this team. Nothing was changed.'];
    }
    if ($outcome === 'too_many') {
        return ['danger', sprintf(
            'That was more than %d members in one action. Nothing was changed — assign a page at a time.',
            Rerm\Roster\AssignOfficers::MAX_SELECTION
        )];
    }
    if ($outcome === 'nothing_to_do') {
        return ['warn', $result['action'] === 'remove'
            ? 'None of those members were assigned to that officer. Nothing was changed.'
            : 'Everyone on this team already has an officer. Nothing to do.'];
    }

    if ($outcome === 'nothing_selected') {
        return ['warn', $result['action'] === 'remove'
            ? 'Nobody was selected. Tick the members you want to remove first.'
            : 'Nobody was selected. Tick the members you want to assign first.'];
    }

    if ($outcome === 'bad_action') {
        // Only reachable from a hand-made POST: every button on the screen
        // carries one of the three actions.
        return ['danger', 'That form did not say what to do. Nothing was changed.'];
    }

    // Anything a future outcome adds. Unreachable today — a test holds every
    // declared outcome to a branch above — and a catch-all saying nothing
    // changed is the safe answer to a question this function cannot read.
    return ['danger', 'Nothing was changed.'];
}

/**
 * The Assign Officers POST (spec 7.4): CSRF, then the write through
 * Rerm\Roster\AssignOfficers — which re-checks Access::allows() with a
 * Subject per selected member and verifies the target officer against the
 * member's own team — then a 303 back to the same team, bucket and page.
 */
function assign_act(Rerm\App $app, Rerm\Auth\User $user): never
{
    // The form carries its list state as ONE hidden query string, parsed here
    // and then whitelisted like any other input.
    $state = [];
    parse_str(is_string($_POST['return'] ?? null) ? $_POST['return'] : '', $state);
    $return = 'assign' . assign_return_query($state);

    if (!Rerm\Csrf::check()) {
        flash_set(...stale_form_notice());
        redirect($app, $return);
    }

    $result = Rerm\Roster\AssignOfficers::fromApp($app)->apply($user, $_POST);

    // An if-chain, not a switch: tests/auth_test.php reads every `case '…':`
    // in this file as a route label, and these outcomes are not routes.
    if ($result['outcome'] === 'no_year') {
        render($app, 'not-found', 'No show year is active', ['reason' => 'no_year'], 404);
        exit;
    }

    flash_set(...assign_notice(
        $result,
        (int) $app->config()->get('roster.max_officers_per_member', 3)
    ));
    redirect($app, $return);
}

// ---------------------------------------------------------------------------
// Designate Users (spec 7.5, 4.4) — Senior Officer and above, through
// Capability::DesignateAllowedUser. Both verbs on one route: the grant,
// revoke and scope forms post back to the search they came from and 303 to
// it. Every write re-checks BOTH questions inside Rerm\Admin\Designate —
// Access::allows() with a Subject for the member, Access::mayGrant() for the
// level — because the route guard proves only that this actor may use the
// screen.
// ---------------------------------------------------------------------------

/** The search state a designate form carries back through its 303. */
function designate_return_query(array $input): string
{
    return return_query($input, [
        'q'    => ['text' => 120],
        'only' => ['granted'],
        'page' => ['int' => 1],
        'size' => ['int' => 0],
    ]);
}

/** Renders Designate Users. */
function designate_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    render($app, 'designate', 'Designate Users', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'      => true,
        'user'      => $user,
        'notices'   => flash_take(),
        'designate' => Rerm\Admin\DesignatePage::fromApp($app)->page($user, $_GET),
    ]);
}

/**
 * The designate POST: CSRF, then the write through Rerm\Admin\Designate,
 * then a 303 back to the same search. The one outcome that is not a redirect
 * is not_found — an out-of-scope or non-existent member gets the same 404 a
 * typed URL would, because this application does not discuss what exists with
 * people who cannot see it.
 */
function designate_act(Rerm\App $app, Rerm\Auth\User $user): never
{
    $state = [];
    parse_str(is_string($_POST['return'] ?? null) ? $_POST['return'] : '', $state);
    $return = 'designate' . designate_return_query($state);

    if (!Rerm\Csrf::check()) {
        flash_set(...stale_form_notice());
        redirect($app, $return);
    }

    $result  = Rerm\Admin\Designate::fromApp($app)->apply($user, $_POST);
    $outcome = $result['outcome'];
    $who     = (string) $result['member_name'];

    // Back to the row acted on (Phase 10.3), by its anchor, with the row
    // still open: an Admin granting a level and then a scope should not
    // have to find the person twice.
    $memberId = (int) ($_POST['member_id'] ?? 0);
    if ($memberId > 0) {
        $return .= (str_contains($return, '?') ? '&' : '?') . 'member=' . $memberId . '#m' . $memberId;
    }

    // An if-chain, not a switch: tests/auth_test.php reads every `case '…':`
    // in this file as a route label, and these outcomes are not routes.
    if ($outcome === 'granted') {
        $message = $who . ' now holds ' . $result['level']->label() . '.';
        if ($result['created'] === true) {
            $message .= ' A login was created with the initial password 1234, which they'
                . ' must change on first sign-in. Nothing was emailed — tell them yourself.';
        } elseif ($result['reactivated'] === true) {
            $message .= ' Their deactivated account was reopened.';
        }
        flash_set('ok', $message);
        redirect($app, $return);
    }

    if ($outcome === 'revoked') {
        flash_set('ok', $result['level']->label() . ' was revoked from ' . $who
            . '. Their title-derived level stands again.');
        redirect($app, $return);
    }

    if ($outcome === 'scope_set') {
        flash_set('ok', 'Scope override saved for ' . $who . '.');
        redirect($app, $return);
    }

    if ($outcome === 'scope_cleared') {
        flash_set('ok', $who . ' is back to the scope of their own member record.');
        redirect($app, $return);
    }

    if ($outcome === 'password_reset') {
        flash_set('ok', $who . "'s password is reset to 1234 and every session they had"
            . ' is signed out. They must choose a new password the next time they sign in.'
            . ' Nothing was emailed — tell them yourself.');
        redirect($app, $return);
    }

    if ($outcome === 'team_scope_set') {
        $n = count($result['teams']);
        flash_set('ok', sprintf(
            '%s now sees %d team%s, and nothing outside them.',
            $who,
            $n,
            $n === 1 ? '' : 's'
        ));
        redirect($app, $return);
    }

    if ($outcome === 'team_scope_cleared') {
        flash_set('ok', $who . ' is no longer narrowed to particular teams.'
            . ' They fall back to their division, or to their own team if their title says so.');
        redirect($app, $return);
    }

    if ($outcome === 'not_scopable') {
        flash_set('warn', 'Only an Officer or a Senior Officer can be narrowed to a set'
            . ' of teams. Anyone above them already sees everything, and a Member has no'
            . ' roster to narrow.');
        redirect($app, $return);
    }

    if ($outcome === 'no_account') {
        flash_set('warn', $who . ' has no login, so there is no password to reset.'
            . ' Grant them a level first.');
        redirect($app, $return);
    }

    if ($outcome === 'unchanged') {
        flash_set('warn', 'Nothing changed — ' . $who . ' already had that.');
        redirect($app, $return);
    }

    if ($outcome === 'nothing_to_revoke') {
        flash_set('warn', $who . ' holds no granted level, so there was nothing to revoke.');
        redirect($app, $return);
    }

    if ($outcome === 'bad_level') {
        flash_set('danger', 'You cannot grant that level. Nothing was changed.');
        redirect($app, $return);
    }

    if ($outcome === 'bad_scope') {
        flash_set('danger', 'That division or team does not exist. Nothing was changed.');
        redirect($app, $return);
    }

    if ($outcome === 'refused') {
        flash_set('danger', 'You may not do that to ' . $who . '. Nothing was changed.');
        redirect($app, $return);
    }

    if ($outcome === 'bad_action') {
        flash_set('danger', 'That form asked for something this screen does not do.');
        redirect($app, $return);
    }

    // not_found: an out-of-scope or non-existent member gets the 404.
    render($app, 'not-found', 'Not found', [], 404);
    exit;
}

// ---------------------------------------------------------------------------
// Flagged for Purge (spec 6.5) — Admin, through Capability::ImportRoster: the
// second half of the import lifecycle rather than a seventh capability. Both
// verbs on one route. Every write inside Rerm\Admin\Purge re-checks
// Access::allows() with a Subject per member, because a bulk purge of fifty
// is fifty questions and not one.
// ---------------------------------------------------------------------------

/** The list state a purge form carries back through its 303. */
function purge_return_query(array $input): string
{
    return return_query($input, [
        'list' => Rerm\Admin\PurgePage::LISTS,
        'page' => ['int' => 1],
        'size' => ['int' => 0],
    ]);
}

/** Renders Flagged for Purge — the flagged list, or the purged one. */
function purge_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    render($app, 'purge', 'Flagged for Purge', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'    => true,
        'user'    => $user,
        'notices' => flash_take(),
        'purge'   => Rerm\Admin\PurgePage::fromApp($app)->page($_GET),
    ]);
}

/**
 * What the Admin is told about a purge or a restore, in one sentence plus
 * whatever it could not do. Everything skipped is named — the count is never
 * left to be inferred from a list that got shorter.
 *
 * @param array<string, mixed> $result
 * @return array{0: string, 1: string} flash kind, message
 */
function purge_notice(array $result): array
{
    $outcome = $result['outcome'];
    $done    = $result['action'] === 'purge' ? 'purged' : 'restored';

    if ($outcome === 'purged' || $outcome === 'restored') {
        $n       = (int) $result['affected'];
        $message = sprintf('%d member%s %s.', $n, $n === 1 ? '' : 's', $done);

        if ($result['names'] !== []) {
            $message .= ' ' . implode(', ', $result['names'])
                . ($n > count($result['names']) ? ', and others.' : '.');
        }

        if ($result['action'] === 'purge') {
            $message .= ' Nothing was deleted — their contact history, assignments'
                . ' and metrics are untouched, and Restore brings them back.';
        }

        if ((int) $result['skipped'] > 0) {
            $message .= sprintf(' %d was outside what you may act on.', (int) $result['skipped']);
        }

        return ['ok', $message];
    }

    if ($outcome === 'not_confirmed') {
        return ['danger', 'Type ' . Rerm\Admin\Purge::CONFIRM_WORD
            . ' exactly, in the box, to purge. Nothing was changed.'];
    }

    if ($outcome === 'nothing_selected') {
        return ['warn', 'Tick the members first. Nothing was changed.'];
    }

    if ($outcome === 'too_many') {
        return ['danger', sprintf(
            'That is more than %d members in one go. Nothing was changed — use a'
            . ' smaller page and do it in batches.',
            Rerm\Admin\Purge::MAX_SELECTION
        )];
    }

    if ($outcome === 'nothing_to_do') {
        return ['warn', 'Nothing changed — those members are already in the state you asked for.'];
    }

    return ['danger', 'That form asked for something this screen does not do.'];
}

/** The purge/restore POST: CSRF, the write, then a 303 back to the same list. */
function purge_act(Rerm\App $app, Rerm\Auth\User $user): never
{
    $state = [];
    parse_str(is_string($_POST['return'] ?? null) ? $_POST['return'] : '', $state);
    $return = 'purge' . purge_return_query($state);

    if (!Rerm\Csrf::check()) {
        flash_set(...stale_form_notice());
        redirect($app, $return);
    }

    $purge = Rerm\Admin\Purge::fromApp($app);

    // THE WORD IS TYPED ON A PAGE THAT NAMES THEM (Phase 10.3). The list
    // page ticks; a purge without the word lands here, on a page listing
    // exactly who was ticked, with the word to type and the ids carried in
    // hidden fields — so a mistyped word re-renders THIS page with the names
    // still on it, where before it 303'd back to a fresh list and forty
    // ticks were gone. An empty or oversized selection never reaches the
    // page: those are the list's own refusals, as before.
    if (($_POST['action'] ?? '') === 'purge'
        && (string) ($_POST['confirm'] ?? '') !== Rerm\Admin\Purge::CONFIRM_WORD
    ) {
        $ids  = is_array($_POST['member_id'] ?? null) ? $_POST['member_id'] : [];
        $rows = count($ids) > Rerm\Admin\Purge::MAX_SELECTION ? [] : $purge->preview($ids);

        if ($rows === []) {
            // Nothing selected, too many, or nothing purgeable among them:
            // apply() names which, and writes nothing on any of them.
            flash_set(...purge_notice($purge->apply($user, ['confirm' => Rerm\Admin\Purge::CONFIRM_WORD] + $_POST)));
            redirect($app, $return);
        }

        $attempted = (string) ($_POST['confirm'] ?? '') !== '';
        render($app, 'purge-confirm', 'Purge these members?', [
            'wide'    => false,
            'user'    => $user,
            'notices' => $attempted
                ? [['danger', 'Type ' . Rerm\Admin\Purge::CONFIRM_WORD . ' exactly, in the box, to purge. '
                    . 'Nothing was changed, and the members you ticked are still listed below.']]
                : [],
            'rows'    => $rows,
            'return'  => is_string($_POST['return'] ?? null) ? $_POST['return'] : '',
            'back'    => $return,
        ]);
        exit;
    }

    flash_set(...purge_notice($purge->apply($user, $_POST)));
    redirect($app, $return);
}

// ---------------------------------------------------------------------------
// Export Roster (spec 7.5, Phase 8 decided 3) — Officer and above, SCOPED
// through Capability::ExportRoster. One export and one code path: every row
// goes through ScopedQuery::forUser() inside Rerm\Export\RosterExport, so an
// Admin's breadth is a consequence of their scope rather than a separate
// button.
// ---------------------------------------------------------------------------

/**
 * The caller's most recent download of one kind (Phase 10.4, spec-v2
 * §9.12), from the audit log — the row the export and the form write
 * BEFORE the body is sent. A download streams from a POST and the page
 * cannot change, so the acknowledgement belongs on the screen's next load:
 * "your last export: 82 rows for 2026, 3 minutes ago". Null when they have
 * never made one.
 *
 * @return ?array{at: string, after: array<string, mixed>}
 */
function last_download(Rerm\App $app, Rerm\Auth\User $user, Rerm\Audit\Action $action): ?array
{
    $read = $app->db()->prepare(
        'SELECT occurred_at, after_json FROM audit_log'
        . ' WHERE actor_user_id = :actor AND action = :action'
        . ' ORDER BY occurred_at DESC, id DESC LIMIT 1'
    );
    $read->execute([':actor' => $user->id, ':action' => $action->value]);
    $row = $read->fetch();
    if (!is_array($row)) {
        return null;
    }

    $after = json_decode((string) ($row['after_json'] ?? ''), true);

    return ['at' => (string) $row['occurred_at'], 'after' => is_array($after) ? $after : []];
}

/** Renders the Export screen — the year, the team filter and the row count. */
function export_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    // The one form posts both buttons (Phase 10.3): "Update the count" is a
    // POST that re-renders from the posted boxes, exactly what Download
    // reads. A GET still renders, from the query, so a link to a selection
    // keeps working.
    $input = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;

    render($app, 'export', 'Export Roster', [
        // A list of choices, not a data table (spec 8.2): the narrow column.
        'wide'    => false,
        'user'    => $user,
        'notices' => flash_take(),
        'export'  => Rerm\Admin\ExportPage::fromApp($app)->page($user, $input),
        'last'    => last_download($app, $user, Rerm\Audit\Action::ExportRoster),
    ]);
}

/**
 * The download. CSRF first, then the file is built to a temp path outside the
 * document root, sent with readfile(), and unlinked — always, including on a
 * failure, because an export is ~1,950 people's home addresses and must not
 * survive on disk.
 *
 * The audit row is written BEFORE the body is sent: the rows have been read
 * and the file has been built by then, which is the fact worth keeping, and a
 * client that disconnects mid-download has still had the data.
 */
function export_act(Rerm\App $app, Rerm\Auth\User $user): void
{
    if (!Rerm\Csrf::check()) {
        flash_set(...stale_form_notice());
        redirect($app, 'export');
    }

    // Update the count: the same POST, without the file (Phase 10.3).
    if (($_POST['action'] ?? '') !== 'download') {
        export_screen($app, $user);

        return;
    }

    $page = Rerm\Admin\ExportPage::fromApp($app)->page($user, $_POST);
    $year = $page['year'];

    if ($year === null) {
        flash_set('danger', 'There is no show year to export.');
        redirect($app, 'export');
    }

    $teamIds = $page['selected_teams'];
    $export  = Rerm\Export\RosterExport::fromApp($app);

    try {
        $built = $export->build($user, (int) $year['id'], (string) $year['label'], $teamIds);
    } catch (Throwable $e) {
        // The one place a failure here is visible. Never a blank 500: on this
        // host app.debug is off in production and an uncaught throw renders
        // nothing at all.
        flash_set('danger', 'The export could not be built: ' . $e->getMessage());
        redirect($app, 'export');
    }

    $export->audit($user, (int) $year['id'], (string) $year['label'], $teamIds, (int) $built['rows']);

    // Nothing about a download is cacheable, and no proxy should keep a copy.
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $built['filename'] . '"');
    header('Content-Length: ' . (string) filesize($built['path']));
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');

    readfile($built['path']);

    // Both temp files, gone, whether or not the client got the whole body.
    $export->discard($built['writer'], $built['path']);
    exit;
}

// ---------------------------------------------------------------------------
// Create Forms (spec-v2 §1, §2) — Officer and above, through
// Capability::CreateForms, and scoped. The menu of forms, and the first form
// on it.
//
// The GET draws the Roster Change Form for a chosen sub-committee; the POST
// turns what was typed into an .xlsx and sends it. Like the export, the file
// is a POST rather than a link: it names members and carries their member
// numbers, which is not something a GET an <img src> can send should produce.
// ---------------------------------------------------------------------------

/** The menu of forms. One entry today; the shape is for the second one. */
function forms_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    render($app, 'forms', 'Create Forms', [
        // A list of choices, not a data table (spec 8.2): the narrow column.
        'wide' => false,
        'user' => $user,
        'last' => last_download($app, $user, Rerm\Audit\Action::CreateForm),
        'year' => active_show_year($app),
    ]);
}

/**
 * The Roster Change Form, as far as it has been filled in. `$confirm` is
 * the resolved form when the download was held for the second look (Phase
 * 14.7, spec-v2 §21.3): the view draws the question above the grid.
 */
function rcf_screen(Rerm\App $app, Rerm\Auth\User $user, array $input, array $notices = [], ?array $confirm = null): void
{
    render($app, 'form-rcf', 'Roster Change Form', [
        // Twelve columns of grid: the wide container, and below 720px the
        // same markup stacks (spec 8.2).
        'wide'    => true,
        'user'    => $user,
        'notices' => $notices === [] ? flash_take() : $notices,
        'rcf'     => Rerm\Forms\RcfPage::fromApp($app)->page($user, $input),
        'confirm' => $confirm,
    ]);
}

/**
 * The two checks both grid screens make before a resolved form goes
 * anywhere (Phase 14.7, spec-v2 §21.2, §21.3, §21.5), as the notices to
 * re-render with — or null when the form may go on.
 *
 * Problems — a row with no title where one is required, a title that is
 * not on the list, an addition with no team — are refused outright, one
 * sentence per row. A form with none that still has a row naming no team
 * is HELD rather than refused, until the POST carries the key for exactly
 * those rows: the caller draws the question and the key beside the grid.
 *
 * @param array<string, mixed> $form  RcfPage::formFromInput()'s answer
 * @param array<string, mixed> $input the raw POST
 * @return ?array{notices: array<int, array{0: string, 1: string}>, confirm: ?array<string, mixed>}
 */
function rcf_held(array $form, array $input, string $verb): ?array
{
    if ($form['problems'] !== []) {
        return [
            'notices' => array_map(static fn (string $p): array => ['danger', $p], $form['problems']),
            'confirm' => null,
        ];
    }

    if (!Rerm\Forms\RcfPage::confirmed($form, $input)) {
        $n = count($form['confirm']);

        return [
            'notices' => [['warn', sprintf(
                '%d %s no team. Check what the roster says below, then confirm or go back, before the form is %s.',
                $n,
                $n === 1 ? 'row names' : 'rows name',
                $verb
            )]],
            'confirm' => $form,
        ];
    }

    return null;
}

/**
 * The download. CSRF first, then the form is built to a temp path outside the
 * document root, sent with readfile(), and unlinked — always, including on a
 * failure, because a filled-in RCF names members and must not survive on disk.
 *
 * A form with no sub-committee and a form with no rows are both refused, and
 * refused BACK ONTO THE SCREEN with everything still typed in: twenty-five
 * rows is too much work to lose to a validation message. That is why this
 * re-renders rather than redirecting — a 303 would have to carry the whole
 * form in a query string to do the same thing.
 *
 * The audit row is written BEFORE the body is sent: the rows have been read
 * and the file has been built by then, which is the fact worth keeping.
 */
function rcf_act(Rerm\App $app, Rerm\Auth\User $user): void
{
    if (!Rerm\Csrf::check()) {
        rcf_screen($app, $user, $_POST, [stale_form_notice()]);
        exit;
    }

    // "Load this sub-committee" is the same POST with a different button.
    // It re-renders with everything still typed in, which is why changing the
    // sub-committee costs nothing: a link back to a GET would throw away
    // twenty-five rows.
    if (($_POST['action'] ?? '') !== 'download') {
        rcf_screen($app, $user, $_POST);
        exit;
    }

    $page = Rerm\Forms\RcfPage::fromApp($app);
    $form = $page->formFromInput($user, $_POST);

    if ($form['subcommittee'] === '') {
        rcf_screen($app, $user, $_POST, [['danger',
            'Choose the sub-committee this form is about before downloading it.']]);
        exit;
    }

    $filled = 0;
    foreach ($form['entries'] as $entry) {
        if (!Rerm\Forms\RosterChangeForm::entryIsBlank($entry)) {
            $filled++;
        }
    }

    if ($filled === 0) {
        rcf_screen($app, $user, $_POST, [['warn',
            'Nothing is filled in yet, so there is no change to ask for. '
            . 'Add at least one row.']]);
        exit;
    }

    // A row that is wrong, or a row that needs a second look (Phase 14.7):
    // back onto the screen with everything still typed in, like the two
    // refusals above.
    $held = rcf_held($form, $_POST, 'downloaded');
    if ($held !== null) {
        rcf_screen($app, $user, $_POST, $held['notices'], $held['confirm']);
        exit;
    }

    $rcf = Rerm\Forms\RosterChangeForm::fromApp($app);

    try {
        $built = $rcf->build($form);
    } catch (Throwable $e) {
        // Never a blank 500: app.debug is off in production and an uncaught
        // throw renders nothing at all.
        rcf_screen($app, $user, $_POST, [['danger',
            'The form could not be built: ' . $e->getMessage()]]);
        exit;
    }

    // KEPT before it is sent (Phase 11, spec-v2 §12): the form and its lines
    // land in rcf / rcf_row so it can be downloaded again and tracked. A
    // form that cannot be kept is not sent — a file that left with no
    // record of it is exactly what this phase exists to stop.
    $year = active_show_year($app);
    if ($year === null) {
        $rcf->discard($built['sheet'], $built['path']);
        rcf_screen($app, $user, $_POST, [['danger',
            'No show year is active, so the form cannot be kept and was not downloaded. '
            . 'An Admin makes a show year active on Show Year.']]);
        exit;
    }

    try {
        $rcfId = Rerm\Forms\RcfStore::fromApp($app)->store($user, $year['id'], $form);
    } catch (Throwable $e) {
        $rcf->discard($built['sheet'], $built['path']);
        rcf_screen($app, $user, $_POST, [['danger',
            'The form was built but could not be kept, so it was not downloaded: ' . $e->getMessage()]]);
        exit;
    }

    $rcf->audit($user, $form, (int) $built['rows'], $rcfId);

    rcf_send($rcf, $built);
}

/**
 * Sends a built form and unlinks it — always, whether or not the client got
 * the whole body. Shared by the first download and by Download again.
 *
 * @param array{path: string, filename: string, rows: int, sheet: Rerm\Forms\FormSheet} $built
 */
function rcf_send(Rerm\Forms\RosterChangeForm $rcf, array $built): never
{
    // Nothing about a download is cacheable, and no proxy should keep a copy.
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $built['filename'] . '"');
    header('Content-Length: ' . (string) filesize($built['path']));
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');

    readfile($built['path']);

    // Gone, whether or not the client got the whole body.
    $rcf->discard($built['sheet'], $built['path']);
    exit;
}

// ---------------------------------------------------------------------------
// Track RCFs (spec-v2 §12), Phase 11 — every form made here, kept, and
// where each line of it has got to. Guarded by Capability::CreateForms;
// everybody else's forms are gated inside by Capability::ViewAllForms, and a
// form the caller may not see is the same 404 an out-of-scope member is.
// ---------------------------------------------------------------------------

/** The list: a search box, the caller's own forms, and everyone else's. */
function rcfs_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    // Since Phase 13 this reads rcf.source (012), so the same guard the
    // import screens carry: a server running newer code against an older
    // database says which migration is missing rather than going blank.
    $blocker = import_schema_blocker($app);
    if ($blocker !== null) {
        render($app, 'import', 'Track RCFs', [
            'wide'    => false,
            'user'    => $user,
            'blocked' => $blocker,
            'notices' => [],
            'preview' => null,
            'staged'  => [],
            'applied' => [],
            'failedBatches' => [],
            'teams'   => [],
        ]);

        return;
    }

    $tracking = Rerm\Forms\RcfTracking::fromApp($app);

    render($app, 'rcfs', 'Track RCFs', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'     => true,
        'user'     => $user,
        'notices'  => flash_take(),
        'tracking' => [
            'mine'    => $tracking->mine($user),
            'others'  => $tracking->others($user, max(1, (int) ($_GET['page'] ?? 1))),
            'search'  => $tracking->search($user, is_string($_GET['member'] ?? null) ? $_GET['member'] : ''),
            // Every change requested, line by line (Phase 13, spec-v2 §14.5):
            // generated here or uploaded, opening on the lines not yet
            // fulfilled.
            'changes' => $tracking->changes(
                $user,
                is_string($_GET['lines'] ?? null) ? $_GET['lines'] : 'open',
                max(1, (int) ($_GET['lpage'] ?? 1))
            ),
            // The upload card, for whoever may add a form to the record.
            // mayUse is the level question; the route it posts to re-checks.
            'upload'  => Rerm\Auth\Access::mayUse($user, Rerm\Auth\Capability::UploadForms)
                ? rcf_upload_limits()
                : null,
            // RCF entries not yet on a form (Phase 14, spec-v2 §15.4): every
            // pending or approved entry the caller may see, with where it is.
            'entries' => Rerm\Forms\RcfEntries::fromApp($app)->pendingFor($user),
        ],
    ]);
}

/** One kept form, or the 404 a form the caller may not see gets. */
function rcf_one_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    $rcf = Rerm\Forms\RcfTracking::fromApp($app)->one($user, (int) ($_GET['id'] ?? 0));
    if ($rcf === null) {
        render($app, 'not-found', 'Not found', [], 404);

        return;
    }

    render($app, 'rcf', 'Roster Change Form — ' . $rcf['form']['subcommittee'], [
        'wide'    => true,
        'user'    => $user,
        'notices' => flash_take(),
        'rcf'     => $rcf,
        // A consolidated form (Phase 14) says which entries it was cut from.
        'entries' => ($rcf['form']['source'] ?? 'generated') === 'consolidated'
            ? Rerm\Forms\RcfEntries::fromApp($app)->onForm($user, (int) $rcf['form']['id'])
            : [],
        // And may be VOIDED by its generator or an Admin (Phase 14.2,
        // spec-v2 §17). The screen's question; the POST asks it again.
        'mayVoid' => Rerm\Forms\RcfEntries::mayVoid($user, $rcf['form']),
    ]);
}

/**
 * The form's writes: the tracking save, the two "today" buttons, and
 * Download again. Everything but the download 303s back to the form with a
 * flash (spec-v2 §9.11); the download streams and exits, like the first
 * one, and is logged like the first one — it is the same personal data
 * leaving by the same door.
 */
function rcf_one_act(Rerm\App $app, Rerm\Auth\User $user): never
{
    $id   = (int) ($_POST['id'] ?? 0);
    $back = 'rcf?id=' . $id;

    if (!Rerm\Csrf::check()) {
        flash_set(...stale_form_notice());
        redirect($app, $back);
    }

    $tracking = Rerm\Forms\RcfTracking::fromApp($app);
    $action   = (string) ($_POST['action'] ?? '');

    if ($action === 'download') {
        if ($tracking->one($user, $id) === null) {
            render($app, 'not-found', 'Not found', [], 404);
            exit;
        }

        $store = Rerm\Forms\RcfStore::fromApp($app);
        $form  = $store->form($id);
        $rcf   = Rerm\Forms\RosterChangeForm::fromApp($app);

        try {
            $built = $rcf->build($form ?? []);
        } catch (Throwable $e) {
            flash_set('danger', 'The form could not be rebuilt: ' . $e->getMessage());
            redirect($app, $back);
        }

        $rcf->audit($user, $form, (int) $built['rows'], $id, true);
        $store->regenerated($id);

        rcf_send($rcf, $built);
    }

    if ($action === 'void') {
        // Phase 14.2 (spec-v2 §17): a consolidated form that was a test run
        // of the flow is taken out of view, with the entries it was cut
        // from, for everybody. RcfEntries::void() re-asks who may; a form
        // the caller may not void, or that is not consolidated, is the
        // same 404 as one they may not see. The form is gone from view the
        // moment this returns, so the way back is the generator's list.
        $voided = Rerm\Forms\RcfEntries::fromApp($app)->void($user, $id, (string) ($_POST['note'] ?? ''));
        if ($voided === null) {
            render($app, 'not-found', 'Not found', [], 404);
            exit;
        }
        if ($voided === -1) {
            flash_set('warn', 'Voiding needs a note saying why — the record keeps it. Nothing changed.');
            redirect($app, $back);
        }

        flash_set('ok', sprintf(
            'Form #%d voided, with %d %s it was made from. Nobody in the chain sees it or them any more; '
            . 'nothing was deleted, and the void is logged with your name and your note.',
            $id,
            $voided,
            $voided === 1 ? 'entry' : 'entries'
        ));
        redirect($app, Rerm\Auth\Access::mayUse($user, Rerm\Auth\Capability::GenerateConsolidatedRcf)
            ? 'rcf-consolidate#generated'
            : 'rcfs');
    }

    if ($action === 'track') {
        $changed = $tracking->track($user, $id, $_POST);
    } elseif (str_ends_with($action, '_today')) {
        $changed = $tracking->markToday($user, $id, substr($action, 0, -6));
    } else {
        $changed = 0;
    }

    if ($changed === null) {
        render($app, 'not-found', 'Not found', [], 404);
        exit;
    }

    if ($changed === 0) {
        flash_set('warn', 'Nothing changed — every line already said that.');
    } else {
        flash_set('ok', 'Saved. ' . $changed . ($changed === 1 ? ' line' : ' lines') . ' updated, and logged with your name.');
    }

    redirect($app, $back);
}

// ---------------------------------------------------------------------------
// Upload RCFs (spec-v2 §14), Phase 13 — Roster Change Forms that arrived by
// email, read into the same record as the ones made here. Admin, through
// Capability::UploadForms (its own row, so it can be widened on purpose).
// Two steps with a preview between them, like every other load: a kept form
// is a record and nothing deletes one, so the only chance to notice a misread
// file is before it is written.
// ---------------------------------------------------------------------------

/**
 * The host's ceilings, for the screen: how many files one request may carry
 * — PHP's max_file_uploads, and it drops the rest in SILENCE, which is why
 * the number is printed beside the control — and the size of each.
 *
 * @return array{max_files: int, file_size: string, post_size: string}
 */
function rcf_upload_limits(): array
{
    $max = (int) ini_get('max_file_uploads');

    return [
        'max_files' => min($max > 0 ? $max : 20, Rerm\Forms\RcfUpload::MAX_FILES),
        'file_size' => (string) ini_get('upload_max_filesize'),
        'post_size' => (string) ini_get('post_max_size'),
    ];
}

/** The refusal for a request body past post_max_size, in this screen's words. */
function rcf_upload_oversize_message(): string
{
    $sent = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);

    return sprintf(
        'The upload was larger than this server accepts in one request (post_max_size is %s; you sent %s). '
        . 'PHP discards the whole request when that happens, including the form itself, so nothing was read. '
        . 'A Roster Change Form is a few dozen kilobytes — upload fewer files at a time.',
        (string) ini_get('post_max_size'),
        $sent > 0 ? number_format($sent / 1048576, 1) . 'M' : 'more'
    );
}

/**
 * The uploaded forms, in the order the browser sent them, as
 * RcfUpload::stage() takes them. A file PHP could not receive is handed over
 * WITH its refusal rather than dropped: it gets a row on the preview saying
 * so, because a form that silently never arrived is a form nobody chases.
 *
 * @return array<int, array{path: ?string, name: string, size: int, error?: string}>
 */
function rcf_upload_files(): array
{
    $sent = $_FILES['forms'] ?? null;
    if (!is_array($sent) || !array_key_exists('name', $sent)) {
        return [];
    }

    // One file arrives as scalars, several as parallel arrays.
    $names = is_array($sent['name']) ? $sent['name'] : [$sent['name']];
    $limit = (string) ini_get('upload_max_filesize');
    $files = [];

    foreach ($names as $i => $name) {
        $field = static fn (string $key, mixed $default): mixed => is_array($sent[$key] ?? null)
            ? ($sent[$key][$i] ?? $default)
            : ($sent[$key] ?? $default);

        $error = (int) $field('error', UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;   // an empty file input, not a file
        }

        $entry = [
            'name' => basename((string) $name),
            'size' => (int) $field('size', 0),
            'path' => null,
        ];

        if ($error !== UPLOAD_ERR_OK) {
            $entry['error'] = match ($error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => sprintf(
                    'This file is larger than %s, this server\'s per-file ceiling. A Roster Change Form '
                    . 'is a few dozen kilobytes, so a file this big is probably something else.',
                    $limit
                ),
                UPLOAD_ERR_PARTIAL   => 'The upload of this file was cut off part way. Try again.',
                UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'The server could not write this file to disk.',
                default              => 'The upload of this file failed (error ' . $error . ').',
            };
        } else {
            $path = (string) $field('tmp_name', '');
            if ($path === '' || !is_uploaded_file($path)) {
                $entry['error'] = 'That was not an uploaded file.';
            } else {
                $entry['path'] = $path;
            }
        }

        $files[] = $entry;
    }

    return $files;
}

/** The upload form, a batch's preview, or what a kept batch became. */
function rcf_upload_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    // This reads the two tables 012 adds, so the import screens' guard.
    $blocker = import_schema_blocker($app);
    if ($blocker !== null) {
        render($app, 'import', 'Upload RCFs', [
            'wide'    => false,
            'user'    => $user,
            'blocked' => $blocker,
            'notices' => [],
            'preview' => null,
            'staged'  => [],
            'applied' => [],
            'failedBatches' => [],
            'teams'   => [],
        ]);

        return;
    }

    $upload = Rerm\Forms\RcfUpload::fromApp($app);
    // A preview read last week was read against a roster and a record that
    // have both moved since.
    $upload->discardExpired();

    $preview = null;
    $batchId = (int) ($_GET['batch'] ?? 0);
    if ($batchId > 0) {
        $preview = $upload->preview($user, $batchId);
        if ($preview === null) {
            render($app, 'not-found', 'Not found', [], 404);

            return;
        }
    }

    render($app, 'rcf-upload', 'Upload RCFs', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'    => true,
        'user'    => $user,
        'notices' => flash_take(),
        'preview' => $preview,
        'recent'  => $upload->recent($user, 10),
        'limits'  => rcf_upload_limits(),
    ]);
}

/**
 * The three writes: read (stage), keep, discard. Each 303s with a flash
 * (spec-v2 §9.11) — to the preview it made, the preview it kept, or the
 * list it threw away.
 */
function rcf_upload_act(Rerm\App $app, Rerm\Auth\User $user): never
{
    // FIRST, before anything reads $_POST — see import_act(): past
    // post_max_size, PHP discards the body and the request arrives looking
    // like a form that was never submitted, and then like a CSRF failure.
    if ($_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        flash_set('danger', rcf_upload_oversize_message());
        redirect($app, 'rcf-upload');
    }

    $batchId = (int) ($_POST['batch_id'] ?? 0);
    $back    = $batchId > 0 ? 'rcf-upload?batch=' . $batchId : 'rcf-upload';

    if (!Rerm\Csrf::check()) {
        flash_set(...stale_form_notice());
        redirect($app, $back);
    }

    $upload = Rerm\Forms\RcfUpload::fromApp($app);
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'stage') {
            $id = $upload->stage($user, rcf_upload_files());
            flash_set('ok', 'Read. NOTHING has been kept yet — this is what was read out of each file, '
                . 'and the button at the bottom is what keeps it.');
            redirect($app, 'rcf-upload?batch=' . $id);
        }

        if ($action === 'keep') {
            $ticked = is_array($_POST['keep'] ?? null) ? array_keys($_POST['keep']) : [];
            $result = $upload->keep($user, $batchId, $ticked);
            flash_set($result['kept'] === 0 ? 'warn' : 'ok', sprintf(
                'Kept %s %s with %s %s%s. Each is logged with your name, and is now on Track RCFs.',
                number_format($result['kept']),
                $result['kept'] === 1 ? 'form' : 'forms',
                number_format($result['lines']),
                $result['lines'] === 1 ? 'line' : 'lines',
                $result['left_out'] > 0 ? ', and left ' . number_format($result['left_out']) . ' out' : ''
            ));
            redirect($app, 'rcf-upload?batch=' . $batchId);
        }

        if ($action === 'discard') {
            $upload->discard($user, $batchId);
            flash_set('warn', 'Upload ' . $batchId . ' was discarded. Nothing was kept.');
            redirect($app, 'rcfs');
        }
    } catch (Rerm\Forms\RcfUploadException $e) {
        flash_set('danger', $e->getMessage());
    } catch (Throwable $e) {
        // Never a blank 500: app.debug is off in production.
        flash_set('danger', 'The upload failed: ' . $e->getMessage());
    }

    redirect($app, $back);
}

// ---------------------------------------------------------------------------
// RCF entries and the approval flow (spec-v2 §15), Phase 14 — one requested
// change at a time, up a chain of approvers an Admin draws, onto a
// consolidated Roster Change Form kept like every other. Four screens, each
// both verbs on one route: the writes post back and 303 to the screen.
//
// The route guard is the LEVEL question (Senior Officer and above; Admin for
// the flow). Which entries each screen shows is the FLOW's question, answered
// inside Rerm\Forms\RcfEntries: a write naming an entry that is not the
// caller's to act on writes nothing.
// ---------------------------------------------------------------------------

/**
 * The migration-013 guard every entry screen shares: a server running newer
 * code against an older database says which migration is missing rather
 * than going blank (rcfs_screen's rule).
 */
function rcf_entries_blocked(Rerm\App $app, Rerm\Auth\User $user, string $title): bool
{
    $blocker = import_schema_blocker($app);
    if ($blocker === null) {
        return false;
    }

    render($app, 'import', $title, [
        'wide'    => false,
        'user'    => $user,
        'blocked' => $blocker,
        'notices' => [],
        'preview' => null,
        'staged'  => [],
        'applied' => [],
        'failedBatches' => [],
        'teams'   => [],
    ]);

    return true;
}

/**
 * Create RCF Requests (the Create RCF Entries screen): the grid, as far as
 * it has been filled in, and the caller's own entries. `$confirm` is the
 * resolved form when the submission was held for the second look (Phase
 * 14.7, spec-v2 §21.3), exactly as rcf_screen() takes it.
 */
function rcf_entries_screen(Rerm\App $app, Rerm\Auth\User $user, array $input, array $notices = [], ?array $confirm = null): void
{
    if (rcf_entries_blocked($app, $user, 'Create RCF Requests')) {
        return;
    }

    $entries = Rerm\Forms\RcfEntries::fromApp($app);
    $page    = Rerm\Forms\RcfPage::fromApp($app)->page($user, $input);

    render($app, 'rcf-entries', 'Create RCF Requests', [
        'wide'    => true,
        'user'    => $user,
        'notices' => $notices === [] ? flash_take() : $notices,
        'rcf'     => $page,
        'mine'    => $entries->mine($user),
        'counts'  => $entries->counts($user),
        'route'   => $entries->routeFor($user),
        'confirm' => $confirm,
        // Where an Admin may route the requests instead (Phase 14.9, spec-v2
        // §23): null for everybody else, so the view draws no control; the
        // choice so far rides along so Load and Add rows keep it.
        'destinations' => $entries->destinations($user, $page['subcommittee']),
        'route_to'     => is_string($input['route_to'] ?? null) ? $input['route_to'] : '',
    ]);
}

/**
 * The entry screen's writes. Load and Add rows re-render with everything
 * still typed in (rcf_act's rule: five rows of typing is too much to lose to
 * a reload); Submit writes the entries and 303s with a flash saying where
 * they went; a refusal re-renders with the rows intact and the sentence.
 */
function rcf_entries_act(Rerm\App $app, Rerm\Auth\User $user): void
{
    if (!Rerm\Csrf::check()) {
        rcf_entries_screen($app, $user, $_POST, [stale_form_notice()]);
        exit;
    }

    $action  = (string) ($_POST['action'] ?? '');
    $entries = Rerm\Forms\RcfEntries::fromApp($app);

    if ($action === 'withdraw') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($entries->withdraw($user, $id)) {
            flash_set('ok', 'Withdrawn. The request stays on your list as withdrawn, and the withdrawal is logged with your name.');
        } else {
            flash_set('warn', 'That request is not yours to withdraw, or it has already been decided.');
        }
        redirect($app, 'rcf-entries#mine');
    }

    if ($action !== 'submit') {
        rcf_entries_screen($app, $user, $_POST);
        exit;
    }

    $year = active_show_year($app);
    if ($year === null) {
        rcf_entries_screen($app, $user, $_POST, [['danger',
            'No show year is active, so requests cannot be submitted. An Admin makes a show year active on Show Year.']]);
        exit;
    }

    $form = Rerm\Forms\RcfPage::fromApp($app)->formFromInput($user, $_POST);

    // A row that is wrong, or a row that needs a second look (Phase 14.7),
    // before anything is written — and submit() asks about the first
    // again, so nothing reaches the record past this by another route.
    $held = rcf_held($form, $_POST, 'submitted');
    if ($held !== null && $form['subcommittee'] !== '') {
        rcf_entries_screen($app, $user, $_POST, $held['notices'], $held['confirm']);
        exit;
    }

    // Routed (Phase 14.9, spec-v2 §23): an Admin chose an account under
    // Submit, so the rows start on that account's chain. The capability is
    // asked here so a posted route_to from anybody else is simply their own
    // submission, and asked again inside route().
    $routeTo = (int) ($_POST['route_to'] ?? 0);
    $result  = $routeTo > 0 && Rerm\Auth\Access::mayUse($user, Rerm\Auth\Capability::RouteRcfEntries)
        ? $entries->route($user, (int) $year['id'], $form, $routeTo)
        : $entries->submit($user, (int) $year['id'], $form);

    if ($result['refused'] !== null) {
        rcf_entries_screen($app, $user, $_POST, [['warn', $result['refused']]]);
        exit;
    }

    $n = count($result['created']);
    flash_set('ok', trim(sprintf(
        '%d %s submitted and logged with your name. %s %s',
        $n,
        $n === 1 ? 'request' : 'requests',
        match ((string) $result['state']) {
            'top'    => 'You are at the top of the chain, so they are approved: put them on a form on Export Approved Requests to RCF Forms.',
            'routed' => 'Routed to ' . (string) ($result['approver']['name'] ?? 'that account')
                . ': they approve first, and the requests go up their chain from there.',
            default  => 'They are waiting on ' . (string) ($result['approver']['name'] ?? 'your approver') . '.',
        },
        // What the approver was told (Phase 14.6): emailed, or why not, in
        // the one sentence per outcome ApprovalNotice spells.
        $result['notice'] === null ? '' : Rerm\Forms\ApprovalNotice::sentence($result['notice'])
    )));
    redirect($app, 'rcf-entries#mine');
}

/** Approve RCF Requests (the Approve RCF Entries screen): what is waiting on the caller, and what they have decided. */
function rcf_approvals_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    if (rcf_entries_blocked($app, $user, 'Approve RCF Requests')) {
        return;
    }

    $entries = Rerm\Forms\RcfEntries::fromApp($app);

    render($app, 'rcf-approvals', 'Approve RCF Requests', [
        'wide'    => true,
        'user'    => $user,
        'notices' => flash_take(),
        'waiting' => $entries->waitingFor($user),
        'decided' => $entries->decidedBy($user),
        'counts'  => $entries->counts($user),
    ]);
}

/** Approve or return the ticked entries, then 303 back with what happened. */
function rcf_approvals_act(Rerm\App $app, Rerm\Auth\User $user): never
{
    if (!Rerm\Csrf::check()) {
        flash_set(...stale_form_notice());
        redirect($app, 'rcf-approvals');
    }

    $entries = Rerm\Forms\RcfEntries::fromApp($app);
    $ids     = is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [];
    $action  = (string) ($_POST['action'] ?? '');

    if ($ids === []) {
        flash_set('warn', 'Nothing was ticked, so nothing changed.');
        redirect($app, 'rcf-approvals');
    }

    if ($action === 'approve') {
        $result = $entries->approve($user, $ids);
        $total  = $result['advanced'] + $result['approved'];
        if ($total === 0) {
            flash_set('warn', 'None of those requests is waiting on you, so nothing changed.');
        } else {
            $parts = [];
            if ($result['advanced'] > 0) {
                $parts[] = $result['advanced'] . ' moved on to the next approver';
            }
            if ($result['approved'] > 0) {
                $parts[] = $result['approved'] . ' approved outright and ready for you to generate';
            }
            // And whether the next approver was emailed (Phase 14.6).
            $told = array_filter(array_map([Rerm\Forms\ApprovalNotice::class, 'sentence'], $result['notices']));
            flash_set('ok', trim('Approved: ' . implode('; ', $parts) . '. Logged with your name. ' . implode(' ', $told)));
        }
        redirect($app, 'rcf-approvals');
    }

    if ($action === 'return') {
        $returned = $entries->sendBack($user, $ids, (string) ($_POST['note'] ?? ''));
        if ($returned === null) {
            flash_set('warn', 'A return needs a note: the officer who asked has to read why. Nothing changed.');
        } elseif ($returned === 0) {
            flash_set('warn', 'None of those requests is waiting on you, so nothing changed.');
        } else {
            flash_set('ok', $returned . ($returned === 1 ? ' request' : ' requests') . ' returned with your note, and logged with your name.');
        }
        redirect($app, 'rcf-approvals');
    }

    redirect($app, 'rcf-approvals');
}

/** Export Approved Requests to RCF Forms (Consolidate RCFs): what ended with the caller's approval, cut into forms. */
function rcf_consolidate_screen(Rerm\App $app, Rerm\Auth\User $user, string $by = 'division'): void
{
    if (rcf_entries_blocked($app, $user, 'Export Approved Requests to RCF Forms')) {
        return;
    }

    $entries = Rerm\Forms\RcfEntries::fromApp($app);
    $by      = isset(Rerm\Forms\RcfEntries::GROUP_BY[$by]) ? $by : 'division';
    $ready   = $entries->readyFor($user);

    render($app, 'rcf-consolidate', 'Export Approved Requests to RCF Forms', [
        'wide'    => true,
        'user'    => $user,
        'notices' => flash_take(),
        'ready'   => $ready,
        'cut'     => Rerm\Forms\RcfEntries::cut($ready, $by),
        'by'      => $by,
        'forms'   => $entries->generatedForms($user),
        'counts'  => $entries->counts($user),
    ]);
}

/**
 * Regroup re-renders with the other cut; Generate keeps the forms and 303s
 * back with how many, so the list below the button shows them. Nothing is
 * downloaded here (spec-v2 §15.5): the forms' own pages are where every kept
 * form is downloaded from.
 */
function rcf_consolidate_act(Rerm\App $app, Rerm\Auth\User $user): void
{
    $by = is_string($_POST['by'] ?? null) ? $_POST['by'] : 'division';

    if (!Rerm\Csrf::check()) {
        flash_set(...stale_form_notice());
        redirect($app, 'rcf-consolidate');
    }

    if (($_POST['action'] ?? '') !== 'generate') {
        rcf_consolidate_screen($app, $user, $by);
        exit;
    }

    $year = active_show_year($app);
    if ($year === null) {
        flash_set('danger', 'No show year is active, so no form can be kept. An Admin makes a show year active on Show Year.');
        redirect($app, 'rcf-consolidate');
    }

    $ids = is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [];
    if ($ids === []) {
        flash_set('warn', 'Nothing was ticked, so no form was generated.');
        redirect($app, 'rcf-consolidate');
    }

    try {
        $result = Rerm\Forms\RcfEntries::fromApp($app)->generate(
            $user,
            (int) $year['id'],
            $ids,
            $by,
            Rerm\Forms\RcfStore::fromApp($app)
        );
    } catch (Throwable $e) {
        flash_set('danger', 'The forms could not be kept, so nothing was generated: ' . $e->getMessage());
        redirect($app, 'rcf-consolidate');
    }

    if ($result['forms'] === []) {
        flash_set('warn', 'None of those requests is yours to generate, so no form was made.');
        redirect($app, 'rcf-consolidate#generated');
    }

    $n = count($result['forms']);
    if ($n === 1) {
        // The common case — a Division Chairman's one form — lands on the
        // form itself (Phase 14.3): the download, the RCF number and the
        // sent buttons are all there, and a list of one is a detour.
        flash_set('ok', sprintf(
            'Form #%d generated from %d %s and logged with your name. It is kept; download it from here.',
            $result['forms'][0],
            $result['entries'],
            $result['entries'] === 1 ? 'entry' : 'entries'
        ));
        redirect($app, 'rcf?id=' . $result['forms'][0]);
    }

    flash_set('ok', sprintf(
        '%d forms generated from %d %s and logged with your name. Download each one below, or open it to read it over.',
        $n,
        $result['entries'],
        $result['entries'] === 1 ? 'entry' : 'entries'
    ));
    redirect($app, 'rcf-consolidate#generated');
}

/** Create Approval Flow: every account at Senior Officer and above, and who approves each. */
function approval_flow_screen(Rerm\App $app, Rerm\Auth\User $user, array $notices = []): void
{
    if (rcf_entries_blocked($app, $user, 'Approval Flow')) {
        return;
    }

    $selected = (int) ($_GET['account'] ?? $_POST['account'] ?? 0);

    render($app, 'approval-flow', 'Approval Flow', [
        'wide'     => true,
        'user'     => $user,
        'notices'  => $notices === [] ? flash_take() : $notices,
        'accounts' => Rerm\Forms\ApprovalFlow::fromApp($app)->accounts(),
        'selected' => $selected > 0 ? $selected : null,
    ]);
}

/** Saves one account's approver; a loop is refused by name with nothing written. */
function approval_flow_act(Rerm\App $app, Rerm\Auth\User $user): void
{
    if (!Rerm\Csrf::check()) {
        flash_set(...stale_form_notice());
        redirect($app, 'approval-flow');
    }

    $result  = Rerm\Forms\ApprovalFlow::fromApp($app)->save($user, $_POST);
    $account = (int) ($_POST['account'] ?? 0);

    if ($result['refused'] !== null) {
        // Back onto the row, with the sentence, and the choice still open.
        approval_flow_screen($app, $user, [['danger', $result['refused']]]);
        exit;
    }

    if ($result['saved'] === 0) {
        flash_set('warn', 'Nothing changed — that is what was already drawn.');
    } else {
        flash_set('ok', 'Saved, and logged with your name.');
    }
    redirect($app, 'approval-flow' . ($account > 0 ? '#a' . $account : ''));
}

// ---------------------------------------------------------------------------
// Sign In As (Phase 14.1, spec-v2 §16) — Admin, through Capability::SignInAs.
// The screen lists every account the Admin may run their session as; the
// start is a POST on the same route; the way back is /sign-out-as, which is
// SIGNED_IN because it is pressed while the request runs as somebody the
// capability guard would refuse. Rerm\Auth\Auth owns the mechanism and
// re-asks every refusal on every request; this is the two screens' worth of
// plumbing around it.
// ---------------------------------------------------------------------------

/** Renders Sign In As: the accounts, with where each one's entries go. */
function sign_in_as_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    render($app, 'sign-in-as', 'Sign In As', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'     => true,
        'user'     => $user,
        'notices'  => flash_take(),
        'signInAs' => Rerm\Admin\SignInAsPage::fromApp($app)->page($user, $_GET),
    ]);
}

/**
 * The start: CSRF, then Auth::signInAs(), then a 303 to the menu AS the
 * account — the first screen the person themselves would land on — or back
 * here with the refusal. The capability guard proved the Admin's level;
 * signInAs() asks it again, with the target's, before it writes the key.
 */
function sign_in_as_act(Rerm\App $app, Rerm\Auth\Auth $auth): never
{
    if (!Rerm\Csrf::check()) {
        flash_set(...stale_form_notice());
        redirect($app, 'sign-in-as');
    }

    $userId  = (int) ($_POST['user_id'] ?? 0);
    $refusal = $userId > 0 ? $auth->signInAs($userId) : 'Pick an account to sign in as.';

    if ($refusal !== null) {
        flash_set('danger', $refusal . ' Nothing was changed.');
        redirect($app, 'sign-in-as');
    }

    $acting = $auth->currentUser();
    flash_set('ok', 'You are now signed in as ' . ($acting?->displayName ?? 'that account')
        . '. Everything you see and do is theirs until you press the button in the bar to come back; '
        . 'the record keeps your name beside it.');
    redirect($app, 'menu');
}

/** The way back: Auth::signOutAs() — a no-op when nobody is acting. */
function sign_out_as_act(Rerm\App $app, Rerm\Auth\Auth $auth): void
{
    if (!$auth->acting()) {
        return;
    }

    $acted = $auth->currentUser();
    $auth->signOutAs();

    $holder = $auth->currentUser();
    flash_set('ok', 'Back in your own account'
        . ($holder !== null ? ', ' . $holder->displayName : '')
        . ($acted !== null ? '. You are no longer signed in as ' . $acted->displayName . '.' : '.'));
}

// ---------------------------------------------------------------------------
// Show Year (spec 5.1, Phase 8 decided 1 and 5) — Admin, through
// Capability::ManageShowYear. Create, set active, open/close, and the
// rollover. Everything that changes state is a POST with a token; the
// rollover PREVIEW is a GET, because it writes nothing and a link that says
// "show me what would happen" should be shareable.
// ---------------------------------------------------------------------------

/** Renders Show Year, including the rollover preview when one was asked for. */
function show_year_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    $years = Rerm\Admin\ShowYears::fromApp($app);
    $all   = $years->years();

    // The two ends of the rollover, defaulted so the form is never empty:
    // from the newest year that is not the target, into the active one.
    $from = (int) ($_GET['from_year'] ?? 0);
    $to   = (int) ($_GET['to_year'] ?? 0);

    $ids  = array_map(static fn (array $y): int => $y['id'], $all);
    $open = array_values(array_filter($all, static fn (array $y): bool => $y['is_open']));

    if (!in_array($from, $ids, true)) {
        $from = $ids[0] ?? 0;
    }
    if (!in_array($to, array_map(static fn (array $y): int => $y['id'], $open), true)) {
        $to = $open[0]['id'] ?? 0;
    }

    // The preview costs a query, so it runs only when both ends are real and
    // different — never on the first render of the page.
    $preview = null;
    if (isset($_GET['from_year'], $_GET['to_year']) && $from > 0 && $to > 0 && $from !== $to) {
        $preview = $years->rolloverPreview($from, $to);
    }

    // The step before Make active and Re-open (Phase 10.3): ?confirm= names
    // the action and ?year= the year, chosen FROM the list — an id that is
    // not a year, or a year already in that state, is simply no card.
    $confirm     = null;
    $confirmWhat = is_string($_GET['confirm'] ?? null) && in_array($_GET['confirm'], ['activate', 'open'], true)
        ? $_GET['confirm']
        : null;
    if ($confirmWhat !== null) {
        $wanted = (int) ($_GET['year'] ?? 0);
        foreach ($all as $row) {
            $applies = $confirmWhat === 'activate' ? !$row['is_active'] : !$row['is_open'];
            if ($row['id'] === $wanted && $applies) {
                $current = null;
                foreach ($all as $other) {
                    if ($other['is_active']) {
                        $current = $other['label'];
                    }
                }
                $confirm = ['what' => $confirmWhat, 'year' => $row, 'current' => $current];
            }
        }
    }

    render($app, 'show-year', 'Show Year', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'     => true,
        'user'     => $user,
        'notices'  => flash_take(),
        'showYear' => [
            'years'     => $all,
            'from_year' => $from,
            'to_year'   => $to,
            'preview'   => $preview,
            'confirm'   => $confirm,
        ],
    ]);
}

/**
 * What the Admin is told about a show-year change.
 *
 * @param array<string, mixed> $result
 * @return array{0: string, 1: string} flash kind, message
 */
function show_year_notice(array $result): array
{
    $outcome = $result['outcome'];
    $label   = (string) $result['label'];

    if ($outcome === 'created') {
        return ['ok', 'Show year ' . $label . ' was created, open and not yet active.'];
    }

    if ($outcome === 'activated') {
        return ['ok', $label . ' is now the active show year. Every officer sees it from their next page load.'];
    }

    if ($outcome === 'opened') {
        return ['ok', $label . ' is open again and accepts changes.'];
    }

    if ($outcome === 'closed') {
        $message = $label . ' is closed and read-only.';
        $frozen  = (int) $result['in_progress'];
        if ($frozen > 0) {
            $message .= sprintf(
                ' %d metric%s frozen mid-chase, exactly as %s. Nothing was cleared.',
                $frozen,
                $frozen === 1 ? ' was' : 's were',
                $frozen === 1 ? 'it was' : 'they were'
            );
        }

        return ['ok', $message];
    }

    if ($outcome === 'carried') {
        $carried = (int) $result['carried'];
        $dropped = (int) $result['dropped'];

        $message = sprintf(
            '%d assignment%s carried into %s.',
            $carried,
            $carried === 1 ? '' : 's',
            $label
        );

        if ($dropped > 0) {
            $message .= sprintf(
                ' %d %s dropped because the officer no longer qualifies — those members'
                . ' are unassigned in %s and show up on Assign Officers.',
                $dropped,
                $dropped === 1 ? 'was' : 'were',
                $label
            );
        }

        return ['ok', $message];
    }

    if ($outcome === 'nothing_to_carry') {
        return ['warn', 'There was nothing to carry between those two years.'];
    }

    if ($outcome === 'not_confirmed') {
        return ['danger', 'Type ' . Rerm\Admin\ShowYears::CONFIRM_WORD
            . ' exactly, in the box, to go ahead. Nothing was changed.'];
    }

    if ($outcome === 'bad_label') {
        return ['danger', 'A show year needs a name of 1 to 32 characters. Nothing was created.'];
    }

    if ($outcome === 'duplicate_label') {
        return ['danger', 'There is already a show year called ' . $label . '.'];
    }

    if ($outcome === 'bad_dates') {
        return ['danger', 'Those dates do not make sense — check the format and that the'
            . ' start is not after the end. Nothing was created.'];
    }

    if ($outcome === 'same_year') {
        return ['warn', 'Pick two different show years to carry between.'];
    }

    if ($outcome === 'target_closed') {
        return ['danger', $label . ' is closed. Re-open it before carrying anything into it.'];
    }

    if ($outcome === 'unchanged') {
        return ['warn', 'Nothing changed — ' . $label . ' was already in that state.'];
    }

    if ($outcome === 'not_found') {
        return ['danger', 'That show year does not exist. Nothing was changed.'];
    }

    return ['danger', 'That form asked for something this screen does not do.'];
}

/** The show-year POST: CSRF, the write, then a 303 back to the screen. */
function show_year_act(Rerm\App $app, Rerm\Auth\User $user): never
{
    if (!Rerm\Csrf::check()) {
        flash_set(...stale_form_notice());
        redirect($app, 'show-year');
    }

    flash_set(...show_year_notice(Rerm\Admin\ShowYears::fromApp($app)->apply($user, $_POST)));
    redirect($app, 'show-year');
}

// ---------------------------------------------------------------------------
// The Audit Log (spec 7.5) — Admin, through Capability::ViewAuditLog.
// READ-ONLY: no POST, no CSRF check and no write path at all, because an
// audit row is append-only and outlives whatever it describes. The filter is
// a GET so a link to one investigation is shareable.
// ---------------------------------------------------------------------------

/** Renders the Audit Log. */
function audit_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    render($app, 'audit', 'Audit Log', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'  => true,
        'user'  => $user,
        'audit' => Rerm\Admin\AuditPage::fromApp($app)->page($_GET),
    ]);
}

// ---------------------------------------------------------------------------
// The Email Log (Phase 14.8, spec-v2 §22) — Admin, through
// Capability::ViewAuditLog: the second read-only log of what the application
// did, guarded by the same row as the first. READ-ONLY, like the audit log:
// no POST, no CSRF check, no write path. The Mailer writes it.
// ---------------------------------------------------------------------------

/** Renders the Email Log. */
function email_log_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    render($app, 'email-log', 'Email Log', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'  => true,
        'user'  => $user,
        'log'   => Rerm\Admin\EmailLogPage::fromApp($app)->page($_GET),
    ]);
}

// ---------------------------------------------------------------------------
// Look Up Members (Phase 12, spec-v2 §13) — Admin, through
// Capability::LookUpMembers. A pasted list of member numbers, answered with
// where each one stands: placement, on the roster or not, first seen, what
// the last import changed, every Roster Change Form that named them.
//
// READ-ONLY in every sense: nothing here writes, and the POST exists only
// because a column of three hundred numbers is longer than a query string
// the server will carry. It re-renders rather than redirecting, because
// there is no state change to get past and a 303 would have to carry the
// whole list to draw the same page. The same list arriving as a GET with
// `numbers` is looked up too — that is how a short list is a link, and how
// the way back from a member card keeps the list.
// ---------------------------------------------------------------------------

/**
 * Renders Look Up Members: the box, and the answer when there is one.
 *
 * @param array<int, array{0: string, 1: string}> $notices
 */
function lookup_screen(Rerm\App $app, Rerm\Auth\User $user, string $typed = '', ?array $result = null, array $notices = []): void
{
    // The same guard Import History carries, for the same reason: this
    // reads import_change (010) and rcf_row (011), and a server running
    // newer code against an older database would render a blank page.
    $blocker = import_schema_blocker($app);
    if ($blocker !== null) {
        render($app, 'import', 'Look Up Members', [
            'wide'    => false,
            'user'    => $user,
            'blocked' => $blocker,
            'notices' => [],
            'preview' => null,
            'staged'  => [],
            'applied' => [],
            'failedBatches' => [],
            'teams'   => [],
        ]);

        return;
    }

    render($app, 'lookup', 'Look Up Members', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'    => true,
        'user'    => $user,
        'notices' => $notices,
        'typed'   => $typed,
        'result'  => $result,
    ]);
}

/**
 * The lookup itself, for either verb. A POST is CSRF-checked like every
 * other POST — reaching a route proves nothing — and a stale token draws
 * the box again with the list still in it, because pasting three hundred
 * numbers twice is the work this screen exists to remove.
 */
function lookup_act(Rerm\App $app, Rerm\Auth\User $user): void
{
    $post  = $_SERVER['REQUEST_METHOD'] === 'POST';
    $typed = is_string(($post ? $_POST : $_GET)['numbers'] ?? null) ? ($post ? $_POST : $_GET)['numbers'] : '';

    if ($post && !Rerm\Csrf::check()) {
        lookup_screen($app, $user, $typed, null, [stale_form_notice()]);
        exit;
    }

    if (!$post && trim($typed) === '') {
        lookup_screen($app, $user);
        exit;
    }

    lookup_screen($app, $user, $typed, Rerm\Admin\LookupPage::fromApp($app)->lookUp($user, $typed));
    exit;
}

// ---------------------------------------------------------------------------
// Manage Teams (spec 7.3) — Admin, through Capability::ManageTeams. team.area
// only: it is display grouping, and a test holds Access, ScopedQuery,
// EligibleOfficers and AssignOfficers clean of the column, comments included.
// ---------------------------------------------------------------------------

/** Renders Manage Teams — every team, one editor open at a time. */
function teams_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    render($app, 'teams', 'Manage Teams', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'    => true,
        'user'    => $user,
        'notices' => flash_take(),
        'teams'   => Rerm\Admin\TeamsPage::fromApp($app)->page($_GET),
    ]);
}

/** The area POST: CSRF, the write, then a 303 back to the list. */
function teams_act(Rerm\App $app, Rerm\Auth\User $user): never
{
    if (!Rerm\Csrf::check()) {
        flash_set(...stale_form_notice());
        redirect($app, 'teams');
    }

    $result  = Rerm\Admin\TeamsPage::fromApp($app)->save($user, $_POST);
    $outcome = $result['outcome'];

    // An if-chain, not a switch: tests/auth_test.php reads every `case '…':`
    // in this file as a route label, and these outcomes are not routes.
    if ($outcome === 'saved') {
        flash_set('ok', $result['team'] . ' now groups under ' . $result['area'] . '.');
    } elseif ($outcome === 'cleared') {
        flash_set('ok', $result['team'] . ' has no area and groups under (No area).');
    } elseif ($outcome === 'unchanged') {
        flash_set('warn', 'Nothing changed — that was already the area.');
    } elseif ($outcome === 'too_long') {
        flash_set('danger', 'An area name is at most 64 characters. Nothing was changed.');
    } else {
        flash_set('danger', 'That team does not exist. Nothing was changed.');
    }

    // Anchored to the row (Phase 10.3): ninety-six rows, and the one that
    // changed is the one to land on.
    $teamId = (int) ($_POST['team_id'] ?? 0);
    redirect($app, $teamId > 0 ? 'teams#t' . $teamId : 'teams');
}

// ---------------------------------------------------------------------------
// Import (spec 6) — Admin only since Phase 3, through Capability::ImportRoster
// ---------------------------------------------------------------------------

/**
 * Is the database actually carrying the schema this code expects?
 *
 * Deploying is a file copy and applying a migration is a separate, deliberate
 * act — correctly, because a deploy that migrated itself would change the live
 * roster's schema the moment a file landed, with nobody watching. The gap
 * between the two is real, and this is what an Admin walks into during it.
 *
 * Without this check they walk into a BLANK 500: /import queries a column that
 * migration 005 adds, display_errors is Off on the server, and the page comes
 * back zero bytes long. There is no shell on this host to read a log with, so
 * a blank page is the end of the road. It is the same failure Phase 0 shipped
 * — a mount point answering 403 that read like a permissions problem — and it
 * costs four lines to turn into a sentence naming the fix.
 *
 * @return ?string null when the schema is current, else what to do about it
 */
function import_schema_blocker(Rerm\App $app): ?string
{
    try {
        $pending = $app->migrator()->pending();
    } catch (Throwable $e) {
        return 'The database could not be reached, so this screen cannot tell whether the schema '
            . 'is up to date. Check /status for the connection.' . "\n\n" . $e->getMessage();
    }

    if ($pending === []) {
        return null;
    }

    return sprintf(
        "The code on this server is newer than its database: %d migration(s) have never been "
        . "applied (%s).\n\nThis screen reads columns those migrations add, so it would fail "
        . "with a blank page rather than an error you could read. Apply them first, from /setup "
        . "with the same key — migrations are never applied by a deploy, deliberately.",
        count($pending),
        implode(', ', $pending)
    );
}

// ---------------------------------------------------------------------------
// Import History (Phase 10) — Admin, through Capability::ImportRoster.
//
// Read-only: no POST arm, no CSRF check, nothing here writes. The screen
// answers "when did this change, and which file changed it" from
// `import_change`, which the apply writes in the same transaction as the
// change itself.
// ---------------------------------------------------------------------------

/** Renders Import History — every import, one import, or one member. */
function import_history_screen(Rerm\App $app, Rerm\Auth\User $user): void
{
    // The same guard the import screen uses, and for the same reason: this
    // reads a table a pending migration may not have created yet, and a blank
    // page is a worse answer than a sentence saying which migration is
    // missing.
    $blocker = import_schema_blocker($app);
    if ($blocker !== null) {
        render($app, 'import', 'Import History', [
            'wide'    => false,
            'user'    => $user,
            'blocked' => $blocker,
            'notices' => [],
            'preview' => null,
            'staged'  => [],
            'applied' => [],
            'failedBatches' => [],
            'teams'   => [],
        ]);

        return;
    }

    render($app, 'import-history', 'Import History', [
        // A data screen (spec 8.2): the wide container above 720px.
        'wide'    => true,
        'user'    => $user,
        'notices' => flash_take(),
        'history' => Rerm\Import\ImportHistory::fromApp($app)->page($_GET),
    ]);
}

/**
 * Teams, for the team-mode picker.
 *
 * Capped, and deliberately: 96 teams is a long <select> but it is one input,
 * where a control per team would be 96 — and max_input_vars is 1000 with
 * silent truncation past it.
 *
 * @return array<int, array<string, mixed>>
 */
function import_teams(Rerm\App $app): array
{
    try {
        return $app->db()->query(
            'SELECT t.id, t.name, COUNT(m.id) AS members '
            . 'FROM team t LEFT JOIN member m ON m.team_id = t.id AND m.is_system = 0 AND m.purged_at IS NULL '
            . 'WHERE t.is_active = 1 GROUP BY t.id, t.name ORDER BY t.name'
        )->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/** Why an entire request body went missing, in words an Admin can act on. */
function import_oversize_message(): string
{
    $sent = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);

    return sprintf(
        'The upload was larger than this server accepts (post_max_size is %s; you sent %s). '
        . 'PHP discards the whole request body when that happens, including the form itself — '
        . 'so this is a size problem, not a session problem, however it looks. A .csv of the '
        . 'same roster is roughly a third the size of a .xls and imports identically.',
        (string) ini_get('post_max_size'),
        $sent > 0 ? number_format($sent / 1048576, 1) . 'M' : 'more'
    );
}

/**
 * The uploaded roster's temporary path, or a message saying what went wrong.
 *
 * Every branch exists because of a measured limit on this host
 * (docs/hosting.md). The body-too-large case is handled earlier, in
 * import_act(), because by the time execution reaches here $_POST has already
 * had to survive.
 *
 * @return array{0: ?string, 1: string} path, error
 */
function import_uploaded_file(): array
{
    $limit = (string) ini_get('upload_max_filesize');

    $file = $_FILES['roster'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [null, 'Choose a roster file first.'];
    }

    $error = (int) $file['error'];
    if ($error !== UPLOAD_ERR_OK) {
        return [null, match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => sprintf(
                'That file is larger than %s, which is this server\'s upload ceiling. The sample '
                . '.xls is 1.2M and its .csv equivalent is about 0.4M — re-saving as CSV is the '
                . 'quickest way past this, and all three formats import identically.',
                $limit
            ),
            UPLOAD_ERR_PARTIAL   => 'The upload was cut off part way. Try again.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'The server could not write the upload to disk.',
            default              => 'The upload failed (error ' . $error . ').',
        }];
    }

    $path = (string) ($file['tmp_name'] ?? '');
    if ($path === '' || !is_uploaded_file($path)) {
        return [null, 'That was not an uploaded file.'];
    }

    return [$path, ''];
}

/**
 * Runs the import action, if the request is one.
 *
 * The roster is read straight from PHP's own temporary upload and never
 * copied into var/imports. Nothing needs it after parsing — the staged rows
 * are what the apply reads — and the file is ~1,950 people's home addresses,
 * phone numbers and email addresses. The safest place for it is nowhere, and
 * the sha256 on the batch still answers "have we imported this exact file
 * before" without keeping a byte of it.
 *
 * $actor is the signed-in Admin. Since Phase 3 there always is one — the
 * route guard saw to it — and they are recorded on the batch
 * (import_batch.uploaded_by) and on every audit row the apply writes, so
 * "who ran this" has an answer batch 1 never got.
 *
 * @return array{notices: array<int, array{0: string, 1: string}>, batch: ?int}
 */
function import_act(Rerm\App $app, Rerm\Auth\User $actor): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return ['notices' => [], 'batch' => null];
    }

    // FIRST, before anything reads $_POST. When a request body exceeds
    // post_max_size PHP discards $_POST and $_FILES entirely and carries on,
    // so an oversized roster arrives looking like a form that was never
    // submitted — and, one check later, like a CSRF failure. Saying so here is
    // the difference between "your file is too big" and an Admin investigating
    // their session for an afternoon.
    if ($_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        return ['notices' => [['danger', import_oversize_message()]], 'batch' => null];
    }

    $action = $_POST['action'] ?? '';
    if ($action === '') {
        return ['notices' => [], 'batch' => null];
    }

    // Reaching the route proves nothing. Every POST checks the token.
    if (!Rerm\Csrf::check()) {
        return ['notices' => [stale_form_notice()], 'batch' => null];
    }

    $importer = Rerm\Import\Importer::fromApp($app);

    try {
        if ($action === 'stage') {
            [$path, $error] = import_uploaded_file();
            if ($path === null) {
                return ['notices' => [['danger', $error]], 'batch' => null];
            }

            $mode   = (string) ($_POST['mode'] ?? Rerm\Import\Importer::MODE_COMPLETE);
            $teamId = $mode === Rerm\Import\Importer::MODE_TEAM && ($_POST['team_id'] ?? '') !== ''
                ? (int) $_POST['team_id']
                : null;

            $name = (string) ($_FILES['roster']['name'] ?? 'roster');
            // basename only: the browser sends whatever it likes here, and
            // this string is stored and rendered.
            $batchId = $importer->stage($path, basename($name), $mode, $teamId, $actor->id);

            return [
                'notices' => [['ok', 'Read and staged. NOTHING has been written to the roster yet — '
                    . 'this is the diff, and the button at the bottom is what applies it.']],
                'batch'   => $batchId,
            ];
        }

        if ($action === 'apply') {
            $batchId = (int) ($_POST['batch_id'] ?? 0);

            // The pause on the most consequential press in the application
            // (Phase 10.3): the preview is the diff, and the box says the
            // diff was read. Refused here as well as required in the form,
            // because reaching the route proves nothing.
            if (($_POST['confirmed'] ?? '') !== '1') {
                return [
                    'notices' => [['danger', 'Tick the box to say you have read the diff, then apply. '
                        . 'Nothing was written.']],
                    'batch'   => $batchId,
                ];
            }

            $result  = $importer->apply($batchId, $actor->id);

            return [
                'notices' => [['ok', sprintf(
                    'Applied. %s created, %s updated, %s unchanged, %s dropped, %s account(s) '
                    . 'created or changed, %s metric(s) reset to Not started because they moved N to Y.',
                    number_format($result['created']),
                    number_format($result['updated']),
                    number_format($result['unchanged']),
                    number_format($result['dropped']),
                    number_format($result['accounts']),
                    number_format($result['progress_reset'])
                )]],
                'batch'   => $batchId,
            ];
        }

        if ($action === 'discard') {
            $batchId = (int) ($_POST['batch_id'] ?? 0);
            $importer->discard($batchId);

            return ['notices' => [['warn', "Staged batch {$batchId} was discarded. Nothing was written."]], 'batch' => null];
        }
    } catch (Rerm\Import\ImportException $e) {
        return ['notices' => [['danger', $e->getMessage()]], 'batch' => null];
    } catch (Throwable $e) {
        return ['notices' => [['danger', 'The import failed: ' . $e->getMessage()]], 'batch' => null];
    }

    return ['notices' => [], 'batch' => null];
}

/**
 * Officers a contact history load can be attributed to.
 *
 * Every ACTIVE account, not only the chosen team's, because an officer who
 * helped chase another team is not on it — and because the default is a
 * choice the Admin makes once, before the file has even been read, when
 * nothing yet knows which team it is about.
 *
 * @return array<int, array<string, mixed>>
 */
function contacts_officers(Rerm\App $app): array
{
    try {
        return $app->db()->query(
            'SELECT u.id, m.member_number, m.first_name, m.last_name, m.preferred_name,'
            . ' t.name AS team_name'
            . ' FROM app_user u JOIN member m ON m.id = u.member_id'
            . ' LEFT JOIN team t ON t.id = m.team_id'
            . ' WHERE u.is_active = 1 AND m.purged_at IS NULL'
            . ' ORDER BY m.last_name, m.first_name'
        )->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * The uploaded history file's temporary path, or a message saying what went
 * wrong. The roster import's twin, against its own field name.
 *
 * @return array{0: ?string, 1: string} path, error
 */
function contacts_uploaded_file(): array
{
    $file = $_FILES['history'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [null, 'Choose a file first.'];
    }

    $error = (int) $file['error'];
    if ($error !== UPLOAD_ERR_OK) {
        return [null, match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => sprintf(
                "That file is larger than %s, this server's upload ceiling. A contact history "
                . 'is a few hundred rows of text, so a file that big is almost certainly the '
                . 'roster export — which goes to Import Roster instead.',
                (string) ini_get('upload_max_filesize')
            ),
            UPLOAD_ERR_PARTIAL   => 'The upload was cut off part way. Try again.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'The server could not write the upload to disk.',
            default              => 'The upload failed (error ' . $error . ').',
        }];
    }

    $path = (string) ($file['tmp_name'] ?? '');
    if ($path === '' || !is_uploaded_file($path)) {
        return [null, 'That was not an uploaded file.'];
    }

    return [$path, ''];
}

/**
 * Runs the contact history action, if the request is one.
 *
 * The file is read straight from PHP's own temporary upload and never copied
 * anywhere. Nothing needs it after parsing — the staged rows are what the
 * apply reads — and it is a list of who called whom, which is the sort of
 * thing best kept nowhere. The sha256 on the batch still answers "have we
 * loaded this exact file before" without keeping a byte of it.
 *
 * @return array{notices: array<int, array{0: string, 1: string}>, batch: ?int}
 */
function contacts_act(Rerm\App $app, Rerm\Auth\User $actor): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return ['notices' => [], 'batch' => null];
    }

    // FIRST, before anything reads $_POST — see import_act(): past
    // post_max_size, PHP discards the body and the request arrives looking
    // like a form that was never submitted, and then like a CSRF failure.
    if ($_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        return ['notices' => [['danger', import_oversize_message()]], 'batch' => null];
    }

    $action = $_POST['action'] ?? '';
    if ($action === '') {
        return ['notices' => [], 'batch' => null];
    }

    if (!Rerm\Csrf::check()) {
        return ['notices' => [stale_form_notice()], 'batch' => null];
    }

    $importer = Rerm\Import\ContactImporter::fromApp($app);

    try {
        if ($action === 'stage') {
            [$path, $error] = contacts_uploaded_file();
            if ($path === null) {
                return ['notices' => [['danger', $error]], 'batch' => null];
            }

            $officerId = (int) ($_POST['officer_id'] ?? 0);
            $teamId    = ($_POST['team_id'] ?? '') !== '' ? (int) $_POST['team_id'] : null;

            $notices = [];
            $already = $importer->appliedWithSameContents($path);
            if ($already !== null) {
                $notices[] = ['warn', sprintf(
                    'This exact file was already loaded on %s UTC, as batch %s, writing %s '
                    . 'contact(s). Loading it again is safe — every row it already wrote is '
                    . 'recognised below as already logged — but it will probably do nothing.',
                    (string) $already['applied_at'],
                    (string) $already['id'],
                    number_format((int) $already['rows_inserted'])
                )];
            }

            // basename only: the browser sends whatever it likes here, and
            // this string is stored and rendered.
            $name    = basename((string) ($_FILES['history']['name'] ?? 'contacts'));
            $batchId = $importer->stage($path, $name, $officerId, $teamId, $actor->id);

            $notices[] = ['ok', 'Read and checked. NOTHING has been written to the contact log '
                . 'yet — this is what would be, and the button at the bottom is what writes it.'];

            return ['notices' => $notices, 'batch' => $batchId];
        }

        if ($action === 'apply') {
            $batchId = (int) ($_POST['batch_id'] ?? 0);
            $result  = $importer->apply($batchId, $actor->id);

            return [
                'notices' => [['ok', sprintf(
                    'Loaded. %s contact(s) written, %s already logged, %s not landed.',
                    number_format($result['inserted']),
                    number_format($result['duplicate']),
                    number_format($result['skipped'])
                )]],
                'batch'   => $batchId,
            ];
        }

        if ($action === 'discard') {
            $batchId = (int) ($_POST['batch_id'] ?? 0);
            $importer->discard($batchId);

            return [
                'notices' => [['warn', "Batch {$batchId} was discarded. Nothing was written."]],
                'batch'   => null,
            ];
        }
    } catch (Rerm\Import\ImportException $e) {
        return ['notices' => [['danger', $e->getMessage()]], 'batch' => null];
    } catch (Throwable $e) {
        return ['notices' => [['danger', 'The load failed: ' . $e->getMessage()]], 'batch' => null];
    }

    return ['notices' => [], 'batch' => null];
}

// ---------------------------------------------------------------------------
// Dispatch. The guard first — Rerm\Routes names every route and what it
// requires, and a path it does not name is a 404 before any handler runs.
// ---------------------------------------------------------------------------

$path  = $app->requestPath();
$guard = Rerm\Routes::guard($path);

if ($guard === null) {
    render($app, 'not-found', 'Not found', [], 404);
    exit;
}

// Every route gets a session: the public ones render forms whose CSRF tokens
// live in it, and the guarded ones hold the auth_token id in it (spec 3.4).
Rerm\Session::start($app);

$auth  = Rerm\Auth\Auth::fromApp($app);
$user  = null;
$actor = null;

if ($guard !== Rerm\Routes::PUBLIC
    && $guard !== Rerm\Routes::STATUS_KEY
    && $guard !== Rerm\Routes::SETUP_KEY
) {
    $user = $auth->currentUser();

    if ($user === null) {
        redirect($app, 'login');
    }

    // Sign In As (Phase 14.1, spec-v2 §16): $user is the account the request
    // runs as — every guard below, every Access check and every ScopedQuery
    // reads it, which is the point — and $actor is the Admin it really is,
    // or null. Auth has already re-checked that the Admin is still one.
    // Every audit row written from here on carries the Admin's id beside
    // the account's, so the record never says the account did it alone.
    if ($auth->acting()) {
        $actor = $auth->accountHolder();
        Rerm\Audit\AuditLog::setActingAdmin($actor?->id);
    }

    // The forced first change blocks EVERY other screen, direct URLs
    // included (spec 3.2). /password is where it is satisfied and /logout is
    // the one other thing a person half signed-in may do.
    //
    // Not while acting: the password that must change is the ACCOUNT's,
    // and the Admin in its shoes is not the person who should choose it —
    // Designate Users resets one, and /password itself is refused below
    // while acting. A granted account nobody has signed in to yet is
    // exactly the one an Admin walks an approval flow with.
    if ($user->mustChangePassword && $actor === null && $path !== 'password' && $path !== 'logout') {
        redirect($app, 'password');
    }

    // A capability guard on top of being signed in. mayUse() is the level
    // check — no subject exists at routing time; anything a screen does TO a
    // member re-checks Access::allows() with one. The refusal is a 404, not
    // a 403: this application does not discuss what exists with people who
    // cannot see it.
    if ($guard !== Rerm\Routes::SIGNED_IN
        && !Rerm\Auth\Access::mayUse($user, Rerm\Auth\Capability::from($guard))
    ) {
        // Said, since Phase 10.3: the person is signed in and the menu
        // already shows which screens exist, so "not open to your level"
        // gives nothing away that "nothing at this address" kept — and it
        // is true, which the other was not. Members and keys stay 404.
        render($app, 'not-found', 'Not open to your level', ['reason' => 'refused'], 403);
        exit;
    }
}

switch ($path) {
    case '':
        // The landing page is the MENU (Phase 14.6, spec-v2 §20.1), for
        // everybody. Phase 5 had swapped My Roster Status in here for anyone
        // who might use it, when chasing dues was the whole product; since
        // Phase 14 the account signing in is as likely to be here to approve
        // an RCF request, and the menu — grouped by the owner's four
        // headings, with the counts strip a tap away — is the one screen that
        // says what there is to do. /dashboard is unchanged and one tap away.
        // Reads the flash like /menu, because a sign-in's 303 lands here.
        render($app, 'menu', 'Menu', ['user' => $user, 'notices' => flash_take()]);
        break;

    case 'dashboard':
        dashboard_screen($app, $user);
        break;

    case 'menu':
        // Reads the flash since Phase 14.1: Sign In As and the way back
        // both land here, and a 303 whose word is lost reads as a button
        // that did nothing.
        render($app, 'menu', 'Menu', ['user' => $user, 'notices' => flash_take()]);
        break;

    case 'log-contact':
        log_contact_act($app, $user);

        // Unreachable: log_contact_act() redirects or exits.

    case 'login':
        // Already signed in: the menu, not a second login. The link in a
        // recovery email lands here too, which is why this is a redirect
        // rather than an error.
        if ($auth->currentUser() !== null) {
            redirect($app);
        }

        $outcome = login_act($app, $auth);
        render($app, 'login', 'Sign in', [
            'notices'      => $outcome['notices'],
            'memberNumber' => $outcome['member_number'],
        ]);
        break;

    case 'logout':
        // POST only, with a token: a GET that signs somebody out is a GET an
        // <img src> can send.
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && Rerm\Csrf::check()) {
            $auth->signOut();
        }
        redirect($app, 'login');

    case 'password':
        // Not somebody else's (Phase 14.1): an Admin signed in as an account
        // does not get to choose that account's password through its own
        // screen. Designate Users resets one, on the record, as the Admin.
        if ($actor !== null) {
            flash_set('warn', 'Not while signed in as ' . $user->displayName
                . '. Their password is reset from Designate Users; yours, once you are back in your own account.');
            redirect($app, 'menu');
        }

        $notices = password_act($app, $auth, $user);
        render($app, 'password', 'Change password', [
            'notices'   => $notices,
            'user'      => $user,
            'forced'    => $user->mustChangePassword,
            'minLength' => (int) $app->config()->get('auth.min_password_length'),
        ]);
        break;

    case 'forgot':
        // Post, redirect, get (Phase 10.4): the two result states are GET
        // states, so a reload of the confirmation re-reads it rather than
        // re-requesting a link — and the form is one click back.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $outcome = forgot_act($app);
            if ($outcome['notices'] !== []) {
                flash_notices($outcome['notices']);
                redirect($app, 'forgot');
            }
            if ($outcome['no_email']) {
                redirect($app, 'forgot?no_email=' . rawurlencode(mb_substr((string) $outcome['member_number'], 0, 32)));
            }
            redirect($app, 'forgot?sent=1');
        }

        $noEmailFor = is_string($_GET['no_email'] ?? null) ? mb_substr(trim($_GET['no_email']), 0, 32) : '';
        render($app, 'forgot', 'Forgot password', [
            'notices'      => flash_take(),
            'sent'         => ($_GET['sent'] ?? '') === '1',
            'noEmail'      => $noEmailFor !== '',
            'memberNumber' => $noEmailFor,
        ]);
        break;

    case 'reset':
        // Post, redirect, get (Phase 10.4): done is a GET state naming the
        // member number; a refused attempt comes back to the same link with
        // the reason as the flash; a spent link lands on the plain page.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $outcome = reset_act($app);
            if ($outcome['done']) {
                redirect($app, 'reset?done=' . rawurlencode((string) $outcome['member_number']));
            }
            flash_notices($outcome['notices']);
            redirect($app, $outcome['token'] !== null ? 'reset?token=' . rawurlencode($outcome['token']) : 'reset');
        }

        $doneFor = is_string($_GET['done'] ?? null) ? mb_substr(trim($_GET['done']), 0, 32) : '';
        $outcome = $doneFor !== ''
            ? ['notices' => [], 'token' => null, 'member_number' => $doneFor, 'done' => true]
            : reset_act($app);
        render($app, 'reset', 'Reset password', [
            'notices'      => flash_take(),
            'token'        => $outcome['token'],
            'memberNumber' => $outcome['member_number'],
            'done'         => $outcome['done'],
            'minLength'    => (int) $app->config()->get('auth.min_password_length'),
        ]);
        break;

    case 'roster':
        $year = active_show_year($app);
        if ($year === null) {
            render($app, 'not-found', 'No show year is active', ['reason' => 'no_year'], 404);
            break;
        }

        // The guard above answered "may they use this screen" and
        // ScopedQuery inside RosterPage answers "which rows". The one write
        // on these rows — Log contact, since Phase 10.2 — posts to
        // /log-contact, where LogContact checks Access::allows() with a
        // Subject per member; this screen only draws the sheet.
        render($app, 'roster', 'View My Roster', [
            // A data screen (spec 8.2): the wide container above 720px.
            'wide'    => true,
            'user'    => $user,
            'year'    => $year,
            // The flash log-contact leaves when its 303 comes back here.
            'notices' => flash_take(),
            'roster'  => Rerm\Roster\RosterPage::fromApp($app)->page($user, $year['id'], $_GET),
        ]);
        break;

    case 'committee':
        committee_screen($app, $user);
        break;

    case 'dropped':
        dropped_screen($app, $user);
        break;

    case 'member':
        member_screen($app, $user);
        break;

    case 'assign':
        // Both verbs on one route. A POST never falls through: assign_act()
        // 303s to the screen it came from, or renders a 404 for a database
        // with no active show year.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            assign_act($app, $user);
        }

        assign_screen($app, $user);
        break;

    case 'designate':
        // Both verbs on one route. A POST never falls through:
        // designate_act() 303s to the search it came from, or renders a 404
        // for a member the actor may not see.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            designate_act($app, $user);
        }

        designate_screen($app, $user);
        break;

    case 'purge':
        // Both verbs on one route. A POST never falls through: purge_act()
        // 303s to the list it came from.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            purge_act($app, $user);
        }

        purge_screen($app, $user);
        break;

    case 'export':
        // Both verbs on one route. A POST never falls through: export_act()
        // sends the file and exits, 303s back with a flash, or — for Update
        // the count (Phase 10.3) — renders the screen from the posted boxes.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            export_act($app, $user);
            break;
        }

        export_screen($app, $user);
        break;

    case 'forms':
        forms_screen($app, $user);
        break;

    case 'form-rcf':
        // Both verbs on one route. A POST never falls through: rcf_act()
        // sends the file and exits, or re-renders the screen with everything
        // still typed in and exits.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            rcf_act($app, $user);
        }

        rcf_screen($app, $user, $_GET);
        break;

    case 'rcfs':
        // Read-only: a search box and links. No POST, no CSRF.
        rcfs_screen($app, $user);
        break;

    case 'rcf':
        // Both verbs on one route. A POST never falls through: rcf_one_act()
        // sends a file and exits, or 303s back to the form with a flash.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            rcf_one_act($app, $user);
        }

        rcf_one_screen($app, $user);
        break;

    case 'rcf-upload':
        // Both verbs on one route, like /import-contacts. A POST never falls
        // through: rcf_upload_act() 303s to the preview it made, the batch
        // it kept, or the list.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            rcf_upload_act($app, $user);
        }

        rcf_upload_screen($app, $user);
        break;

    case 'rcf-entries':
        // Both verbs on one route (Phase 14). A POST never falls through:
        // rcf_entries_act() 303s with a flash or re-renders with the rows
        // still typed in, and exits.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            rcf_entries_act($app, $user);
        }

        rcf_entries_screen($app, $user, $_GET);
        break;

    case 'rcf-approvals':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            rcf_approvals_act($app, $user);
        }

        rcf_approvals_screen($app, $user);
        break;

    case 'rcf-consolidate':
        // A POST never falls through: Regroup re-renders and exits,
        // Generate 303s.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            rcf_consolidate_act($app, $user);
        }

        rcf_consolidate_screen($app, $user, is_string($_GET['by'] ?? null) ? $_GET['by'] : 'division');
        break;

    case 'approval-flow':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            approval_flow_act($app, $user);
        }

        approval_flow_screen($app, $user);
        break;

    case 'sign-in-as':
        // Both verbs on one route (Phase 14.1, spec-v2 §16). A POST never
        // falls through: sign_in_as_act() 303s to the menu as the account,
        // or back to this screen with the refusal.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            sign_in_as_act($app, $auth);
        }

        sign_in_as_screen($app, $user);
        break;

    case 'sign-out-as':
        // POST only, with a token, like logout — and a no-op when nobody is
        // acting, so the header's button can never do harm. A GET lands on
        // the menu, whoever is asking.
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && Rerm\Csrf::check()) {
            sign_out_as_act($app, $auth);
        }
        redirect($app, 'menu');

    case 'show-year':
        // Both verbs on one route. A POST never falls through:
        // show_year_act() 303s back to the screen with a flash.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            show_year_act($app, $user);
        }

        show_year_screen($app, $user);
        break;

    case 'audit':
        audit_screen($app, $user);
        break;

    case 'email-log':
        email_log_screen($app, $user);
        break;

    case 'lookup':
        // Both verbs on one route, and neither writes: lookup_act() renders
        // the box for a bare GET, and the answer for a POST or a GET with
        // `numbers`, then exits.
        lookup_act($app, $user);

        // Unreachable: lookup_act() exits.

    case 'teams':
        // Both verbs on one route. A POST never falls through: teams_act()
        // 303s back to the list with a flash.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            teams_act($app, $user);
        }

        teams_screen($app, $user);
        break;

    case 'import':
        // BEFORE anything touches the importer, which reads columns a pending
        // migration may not have added yet.
        $blocker = import_schema_blocker($app);
        if ($blocker !== null) {
            render($app, 'import', 'Import Roster', [
                'wide'    => false,
                'blocked' => $blocker,
                'notices' => [],
                'preview' => null,
                'staged'  => [],
                'applied' => [],
                'failedBatches' => [],
                'teams'   => [],
            ]);
            break;
        }

        $importer = Rerm\Import\Importer::fromApp($app);
        // A stale preview was computed against a roster that has since
        // changed, so applying it would write a diff nobody has read.
        $importer->discardExpired();

        // Post, redirect, get (Phase 10.4): the write happens, its notice
        // becomes the flash, and the browser lands on the batch by GET —
        // so a reload of the most dangerous screen in the application
        // re-reads a preview rather than re-posting an apply.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $outcome = import_act($app, $user);
            flash_notices($outcome['notices']);
            $batchId = $outcome['batch'] ?? null;
            redirect($app, 'import' . ($batchId !== null && $batchId > 0 ? '?batch=' . (int) $batchId : ''));
        }

        $notices = flash_take();
        $batchId = isset($_GET['batch']) ? (int) $_GET['batch'] : null;

        $preview = null;
        if ($batchId !== null && $batchId > 0) {
            try {
                $preview = $importer->preview($batchId);
            } catch (Rerm\Import\ImportException $e) {
                $notices[] = ['warn', $e->getMessage()];
            }
        }

        render($app, 'import', 'Import Roster', [
            // A 1,954-row diff is data, not a list of choices (spec 8.2).
            'wide'    => true,
            'blocked' => null,
            'notices' => $notices,
            'preview' => $preview,
            'staged'  => $importer->stagedBatches(10),
            'applied' => $importer->appliedBatches(5),
            // Kept and listed, never swept: a batch that wrote rows and then
            // stopped is the only record of a roster that changed when no
            // import says it did.
            'failedBatches' => $importer->failedBatches(5),
            'teams'   => import_teams($app),
        ]);
        break;

    case 'import-history':
        import_history_screen($app, $user);
        break;

    case 'import-contacts':
        // The same schema guard the roster import carries, for the same
        // reason: this screen reads tables migration 009 adds, and a server
        // running newer code against an older database would render a blank
        // page rather than a sentence saying so.
        $blocker = import_schema_blocker($app);
        if ($blocker !== null) {
            render($app, 'import-contacts', 'Import Contact History', [
                'wide'      => false,
                'blocked'   => $blocker,
                'notices'   => [],
                'preview'   => null,
                'staged'    => [],
                'applied'   => [],
                'teams'     => [],
                'officers'  => [],
                'preselect' => [],
            ]);
            break;
        }

        $contacts = Rerm\Import\ContactImporter::fromApp($app);
        // A preview computed days ago was computed against a contact log that
        // has moved since, so applying it would write a diff nobody has read.
        $contacts->discardExpired();

        // Post, redirect, get (Phase 10.4), as the roster import.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $outcome = contacts_act($app, $user);
            flash_notices($outcome['notices']);
            $batchId = $outcome['batch'] ?? null;
            if ($batchId !== null && $batchId > 0) {
                redirect($app, 'import-contacts?batch=' . (int) $batchId);
            }
            // Phase 10.5: a discard, or a file that would not stage, lands
            // back on the form with the officer and the team still chosen —
            // the next file is almost always for the same pair.
            $keep = [];
            foreach (['officer' => 'officer_id', 'team' => 'team_id'] as $k => $field) {
                $chosen = (int) ($_POST[$k] ?? $_POST[$field] ?? 0);
                if ($chosen > 0) {
                    $keep[$k] = $chosen;
                }
            }
            redirect($app, 'import-contacts' . ($keep === [] ? '' : '?' . http_build_query($keep)));
        }

        $notices = flash_take();
        $batchId = isset($_GET['batch']) ? (int) $_GET['batch'] : null;
        $preselect = [
            'officer' => (int) ($_GET['officer'] ?? 0),
            'team'    => (int) ($_GET['team'] ?? 0),
        ];

        $preview = null;
        if ($batchId !== null && $batchId > 0) {
            try {
                $preview = $contacts->preview($batchId);
            } catch (Rerm\Import\ImportException $e) {
                $notices[] = ['warn', $e->getMessage()];
            }
        }

        render($app, 'import-contacts', 'Import Contact History', [
            // One column for the whole flow (Phase 10.4): the page used to
            // change width between the form and the preview.
            'wide'     => true,
            'blocked'  => null,
            'notices'  => $notices,
            'preview'  => $preview,
            'staged'   => $contacts->stagedBatches(5),
            'applied'  => $contacts->appliedBatches(5),
            'teams'    => import_teams($app),
            'officers' => contacts_officers($app),
            'preselect' => $preselect,
        ]);
        break;

    case 'status':
        if (!status_permitted($app)) {
            render($app, 'not-found', 'Not found', [], 404);
            break;
        }
        render($app, 'status', 'Status', ['checks' => status_checks($app)]);
        break;

    case 'setup':
        if (!setup_permitted($app)) {
            render($app, 'not-found', 'Not found', [], 404);
            break;
        }
        // The action runs, its notice becomes the flash, and the browser is
        // sent back by GET with the key in the address (Phase 10.4): before,
        // the POST left the address bar without the key, so a reload or a
        // Back-then-Forward was a 404 and the operator re-pasted the URL.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            flash_notices(setup_act($app));
            redirect($app, 'setup?key=' . rawurlencode(setup_key_supplied()));
        }
        render($app, 'setup', 'Setup', [
            'state'   => setup_state($app),
            'notices' => flash_take(),
            'key'     => setup_key_supplied(),
        ]);
        break;

    default:
        // Unreachable while the guard table and this switch agree; the test
        // that compares them is what keeps this arm dead.
        render($app, 'not-found', 'Not found', [], 404);
}
