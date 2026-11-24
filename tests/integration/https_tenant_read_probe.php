<?php
declare(strict_types=1);

// R39-H3B1
// Included by https_auth_probe.php.
// Uses only the disposable agenda_r39_staging database.

if (
    !isset($db, $accounts, $admin)
    || !$db instanceof PDO
    || !defined('TEST_DB_R39')
    || $db->query('SELECT DATABASE()')->fetchColumn()
        !== TEST_DB_R39
    || !is_array($accounts)
    || !isset($accounts['a'], $accounts['b'])
    || (int)$accounts['a']['id'] <= 0
    || (int)$accounts['b']['id'] <= 0
    || $accounts['a']['id'] === $accounts['b']['id']
) {
    throw new RuntimeException(
        'Unsafe or incomplete H3B1 test fixture.'
    );
}

// Create two unique active subjects in the disposable DB.

$h3Names = [
    'a' => 'R39H3B1_A_' . strtoupper(
        bin2hex(random_bytes(8))
    ),
    'b' => 'R39H3B1_B_' . strtoupper(
        bin2hex(random_bytes(8))
    ),
];

$h3Ids = [];

$h3Insert = $db->prepare(
    'INSERT INTO materias '
    . '(user_id,nombre,codigo,cuatrimestre,'
    . 'turno,comision,docente,color,activa) '
    . 'VALUES '
    . '(:uid,:name,NULL,NULL,NULL,NULL,NULL,'
    . ':color,1)'
);

foreach (['a', 'b'] as $side) {
    $h3Insert->execute([
        'uid' => $accounts[$side]['id'],
        'name' => $h3Names[$side],
        'color' => '#395a93',
    ]);

    $h3Ids[$side] = (int)$db->lastInsertId();
}

checkR39(
    $h3Ids['a'] > 0
    && $h3Ids['b'] > 0
    && $h3Ids['a'] !== $h3Ids['b'],
    'H3B1_ISOLATED_DB_AND_OWNERS'
);

$h3Fixture = $db->prepare(
    'SELECT COUNT(*) FROM materias '
    . 'WHERE (id=:aid AND user_id=:auid AND nombre=:aname)'
    . ' OR (id=:bid AND user_id=:buid AND nombre=:bname)'
);

$h3FixtureParams = [
    'aid' => $h3Ids['a'],
    'auid' => $accounts['a']['id'],
    'aname' => $h3Names['a'],
    'bid' => $h3Ids['b'],
    'buid' => $accounts['b']['id'],
    'bname' => $h3Names['b'],
];

$h3Fixture->execute($h3FixtureParams);

checkR39(
    (int)$h3Fixture->fetchColumn() === 2,
    'H3B1_TWO_OWNED_SUBJECT_FIXTURES'
);

// Establish fresh A/B sessions. Earlier security tests
// deliberately expired the original sessions.

$h3A = clientR39();
$h3B = clientR39();

$h3AForm = requestR39($h3A, '/login.php');
$h3BForm = requestR39($h3B, '/login.php');

$h3AToken = csrfR39($h3AForm['body']);
$h3BToken = csrfR39($h3BForm['body']);

checkR39(
    $h3AForm['status'] === 200
    && is_string($h3AToken),
    'H3B1_A_LOGIN_FORM_READY'
);

checkR39(
    $h3BForm['status'] === 200
    && is_string($h3BToken),
    'H3B1_B_LOGIN_FORM_READY'
);

$h3ALogin = requestR39(
    $h3A,
    '/login.php',
    [
        'username' => $accounts['a']['username'],
        'password' => $accounts['a']['password'],
        'csrf_token' => $h3AToken,
    ]
);

$h3BLogin = requestR39(
    $h3B,
    '/login.php',
    [
        'username' => $accounts['b']['username'],
        'password' => $accounts['b']['password'],
        'csrf_token' => $h3BToken,
    ]
);

checkR39(
    $h3ALogin['status'] === 303,
    'H3B1_A_LOGIN_ACCEPTED'
);

checkR39(
    $h3BLogin['status'] === 303,
    'H3B1_B_LOGIN_ACCEPTED'
);

// Quick Add is GET-only. Validate owner filtering
// against actual database fixture IDs and names.

$h3QuickA = requestR39(
    $h3A,
    '/api/quick-add.php'
);

$h3QuickB = requestR39(
    $h3B,
    '/api/quick-add.php'
);

$h3JsonA = json_decode(
    $h3QuickA['body'],
    true
);

$h3JsonB = json_decode(
    $h3QuickB['body'],
    true
);

checkR39(
    $h3QuickA['status'] === 200
    && is_array($h3JsonA)
    && ($h3JsonA['ok'] ?? false) === true,
    'H3B1_A_QUICK_ADD_GET_200'
);

checkR39(
    $h3QuickB['status'] === 200
    && is_array($h3JsonB)
    && ($h3JsonB['ok'] ?? false) === true,
    'H3B1_B_QUICK_ADD_GET_200'
);

function h3ContainsSubject(
    array $payload,
    int $id,
    string $name
): bool {
    $materias = $payload['materias'] ?? null;

    if (!is_array($materias)) {
        return false;
    }

    foreach ($materias as $materia) {
        if (
            is_array($materia)
            && (int)($materia['id'] ?? 0) === $id
            && ($materia['nombre'] ?? null) === $name
        ) {
            return true;
        }
    }

    return false;
}

checkR39(
    is_array($h3JsonA)
    && h3ContainsSubject(
        $h3JsonA,
        $h3Ids['a'],
        $h3Names['a']
    )
    && !h3ContainsSubject(
        $h3JsonA,
        $h3Ids['b'],
        $h3Names['b']
    ),
    'H3B1_A_QUICK_ADD_OWN_SUBJECT_ONLY'
);

checkR39(
    is_array($h3JsonB)
    && h3ContainsSubject(
        $h3JsonB,
        $h3Ids['b'],
        $h3Names['b']
    )
    && !h3ContainsSubject(
        $h3JsonB,
        $h3Ids['a'],
        $h3Names['a']
    ),
    'H3B1_B_QUICK_ADD_OWN_SUBJECT_ONLY'
);

// Materias and Agenda HTML must show the owner's
// distinct subject and never the other tenant's marker.

$h3MateriasA = requestR39(
    $h3A,
    '/materias.php'
);

$h3MateriasB = requestR39(
    $h3B,
    '/materias.php'
);

checkR39(
    $h3MateriasA['status'] === 200
    && str_contains(
        $h3MateriasA['body'],
        $h3Names['a']
    )
    && !str_contains(
        $h3MateriasA['body'],
        $h3Names['b']
    ),
    'H3B1_A_MATERIAS_HTML_ISOLATED'
);

checkR39(
    $h3MateriasB['status'] === 200
    && str_contains(
        $h3MateriasB['body'],
        $h3Names['b']
    )
    && !str_contains(
        $h3MateriasB['body'],
        $h3Names['a']
    ),
    'H3B1_B_MATERIAS_HTML_ISOLATED'
);

$h3AgendaA = requestR39(
    $h3A,
    '/agenda.php'
);

$h3AgendaB = requestR39(
    $h3B,
    '/agenda.php'
);

checkR39(
    $h3AgendaA['status'] === 200
    && str_contains(
        $h3AgendaA['body'],
        $h3Names['a']
    )
    && !str_contains(
        $h3AgendaA['body'],
        $h3Names['b']
    ),
    'H3B1_A_AGENDA_HTML_ISOLATED'
);

checkR39(
    $h3AgendaB['status'] === 200
    && str_contains(
        $h3AgendaB['body'],
        $h3Names['b']
    )
    && !str_contains(
        $h3AgendaB['body'],
        $h3Names['a']
    ),
    'H3B1_B_AGENDA_HTML_ISOLATED'
);

// Direct object access: own subject is accessible;
// the opposite tenant's ID must appear nonexistent.

$h3AOwn = requestR39(
    $h3A,
    '/materia.php?id=' . $h3Ids['a']
);

$h3BOwn = requestR39(
    $h3B,
    '/materia.php?id=' . $h3Ids['b']
);

checkR39(
    $h3AOwn['status'] === 200
    && str_contains(
        $h3AOwn['body'],
        $h3Names['a']
    ),
    'H3B1_A_OWN_OBJECT_200'
);

checkR39(
    $h3BOwn['status'] === 200
    && str_contains(
        $h3BOwn['body'],
        $h3Names['b']
    ),
    'H3B1_B_OWN_OBJECT_200'
);

$h3AForeign = requestR39(
    $h3A,
    '/materia.php?id=' . $h3Ids['b']
);

$h3BForeign = requestR39(
    $h3B,
    '/materia.php?id=' . $h3Ids['a']
);

checkR39(
    $h3AForeign['status'] === 404
    && !str_contains(
        $h3AForeign['body'],
        $h3Names['b']
    ),
    'H3B1_A_FOREIGN_OBJECT_404'
);

checkR39(
    $h3BForeign['status'] === 404
    && !str_contains(
        $h3BForeign['body'],
        $h3Names['a']
    ),
    'H3B1_B_FOREIGN_OBJECT_404'
);

// Notifications API must respond with JSON
// in both authenticated tenant sessions.

$h3NotifA = requestR39(
    $h3A,
    '/api/notifications.php'
);

$h3NotifB = requestR39(
    $h3B,
    '/api/notifications.php'
);

checkR39(
    $h3NotifA['status'] === 200
    && is_array(json_decode(
        $h3NotifA['body'],
        true
    )),
    'H3B1_A_NOTIFICATIONS_API_JSON'
);

checkR39(
    $h3NotifB['status'] === 200
    && is_array(json_decode(
        $h3NotifB['body'],
        true
    )),
    'H3B1_B_NOTIFICATIONS_API_JSON'
);

// Special routes: USER must not gain ADMIN access.

$h3InviteA = requestR39(
    $h3A,
    '/admin-invitaciones.php'
);

$h3InviteB = requestR39(
    $h3B,
    '/admin-invitaciones.php'
);

checkR39(
    $h3InviteA['status'] === 403,
    'H3B1_A_ADMIN_INVITES_DENIED'
);

checkR39(
    $h3InviteB['status'] === 403,
    'H3B1_B_ADMIN_INVITES_DENIED'
);

$h3InviteAdmin = requestR39(
    $admin,
    '/admin-invitaciones.php'
);

checkR39(
    $h3InviteAdmin['status'] === 200,
    'H3B1_ADMIN_INVITES_ALLOWED'
);

$h3MfaA = requestR39(
    $h3A,
    '/mfa-configurar.php'
);

$h3MfaB = requestR39(
    $h3B,
    '/mfa-configurar.php'
);

checkR39(
    $h3MfaA['status'] === 403,
    'H3B1_A_ADMIN_MFA_SETUP_DENIED'
);

checkR39(
    $h3MfaB['status'] === 403,
    'H3B1_B_ADMIN_MFA_SETUP_DENIED'
);

$h3MfaAdmin = requestR39(
    $admin,
    '/mfa-configurar.php'
);

checkR39(
    $h3MfaAdmin['status'] === 200,
    'H3B1_ADMIN_MFA_SETUP_ALLOWED'
);

// Negative mutation controls with deliberately
// missing CSRF; all data belongs to the disposable DB.

$h3QuickPost = requestR39(
    $h3A,
    '/api/quick-add.php',
    ['test' => 'method_rejected']
);

checkR39(
    $h3QuickPost['status'] === 405,
    'H3B1_QUICK_ADD_POST_REJECTED_405'
);

$h3MateriasPost = requestR39(
    $h3A,
    '/materias.php',
    [
        'accion' => 'eliminar',
        'id' => (string)$h3Ids['a'],
    ]
);

checkR39(
    $h3MateriasPost['status'] === 403,
    'H3B1_MATERIAS_POST_NO_CSRF_403'
);

$h3AgendaPost = requestR39(
    $h3A,
    '/agenda.php',
    [
        'accion' => 'eliminar',
        'id' => (string)$h3Ids['a'],
    ]
);

checkR39(
    $h3AgendaPost['status'] === 403,
    'H3B1_AGENDA_POST_NO_CSRF_403'
);

$h3NotifPost = requestR39(
    $h3A,
    '/api/notifications.php',
    [
        'action' => 'mark_read',
        'id' => '1',
    ]
);

checkR39(
    $h3NotifPost['status'] === 403,
    'H3B1_NOTIFICATIONS_POST_NO_CSRF_403'
);

$h3VidaPost = requestR39(
    $h3A,
    '/api/vida.php',
    [
        'accion' => 'guardar_nota',
        'indice' => '1',
        'nota' => 'test',
    ]
);

checkR39(
    $h3VidaPost['status'] === 403,
    'H3B1_VIDA_POST_NO_CSRF_403'
);

// Verify both owned database fixtures survived
// all GET and rejected POST requests.

$h3Fixture->execute($h3FixtureParams);

checkR39(
    (int)$h3Fixture->fetchColumn() === 2,
    'H3B1_BOTH_TENANT_FIXTURES_PRESERVED'
);

require __DIR__ . '/https_tenant_mutation_pilot.php';
require __DIR__ . '/https_tenant_materias_update_probe.php';
require __DIR__ . '/https_tenant_agenda_mutation_probe.php';
require __DIR__ . '/https_tenant_task_mutation_probe.php';

curl_close($h3A);
curl_close($h3B);

// END_R39_H3B1
