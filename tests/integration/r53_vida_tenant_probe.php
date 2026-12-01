<?php

if (
    $db->query('SELECT DATABASE()')->fetchColumn()
        !== 'agenda_r39_staging'
    || (int)$accounts['a']['id'] !== 91001
    || (int)$accounts['b']['id'] !== 91002
) {
    throw new RuntimeException('Unsafe Vida fixture');
}

$uid = [
    'a' => (int)$accounts['a']['id'],
    'b' => (int)$accounts['b']['id'],
];

$clients = [
    'a' => clientR39(),
    'b' => clientR39(),
];

$tokens = [];

function vidaJson(array $r): array {
    return json_decode(
        $r['body'],
        true,
        512,
        JSON_THROW_ON_ERROR
    );
}

function vidaSnapshot(PDO $db, int $uid): array {
    $q = $db->prepare(
        'SELECT fecha_nacimiento,horizonte_vida_anios '
        . 'FROM preferencias_usuario WHERE user_id=:uid'
    );
    $q->execute(['uid' => $uid]);
    $preferences = $q->fetchAll();

    $q = $db->prepare(
        'SELECT indice_mes,nivel,nota,updated_at '
        . 'FROM calendario_vida WHERE user_id=:uid '
        . 'ORDER BY indice_mes'
    );
    $q->execute(['uid' => $uid]);

    return [$preferences, $q->fetchAll()];
}

function vidaRow(PDO $db, int $uid, int $index): ?array {
    $q = $db->prepare(
        'SELECT nivel,nota FROM calendario_vida '
        . 'WHERE user_id=:uid AND indice_mes=:idx'
    );

    $q->execute([
        'uid' => $uid,
        'idx' => $index,
    ]);

    $row = $q->fetch();

    return $row === false ? null : $row;
}

function vidaPost(
    CurlHandle $client,
    string $token,
    string $action,
    array $fields = []
): array {
    return requestR39(
        $client,
        '/api/vida.php',
        array_merge([
            'csrf_token' => $token,
            'accion' => $action,
        ], $fields)
    );
}

foreach (['a', 'b'] as $side) {
    $form = requestR39($clients[$side], '/login.php');
    $token = csrfR39($form['body']);

    checkR39(
        $form['status'] === 200
        && $form['verify'] === 0
        && is_string($token),
        "VIDA_{$side}_LOGIN_FORM"
    );

    $login = requestR39(
        $clients[$side],
        '/login.php',
        [
            'username' => $accounts[$side]['username'],
            'password' => $accounts[$side]['password'],
            'csrf_token' => $token,
        ]
    );

    checkR39(
        $login['status'] === 303,
        "VIDA_{$side}_LOGIN_ACCEPTED"
    );

    $quick = requestR39(
        $clients[$side],
        '/api/quick-add.php'
    );

    $payload = vidaJson($quick);
    $tokens[$side] = $payload['csrf_token'] ?? null;

    checkR39(
        $quick['status'] === 200
        && is_string($tokens[$side])
        && strlen($tokens[$side]) === 64,
        "VIDA_{$side}_AUTHENTICATED_TOKEN"
    );
}

checkR39(
    $tokens['a'] !== $tokens['b'],
    'VIDA_CSRF_SESSIONS_ISOLATED'
);

$dates = [
    'a' => '2000-05-15',
    'b' => '1998-09-20',
];

foreach (['a', 'b'] as $side) {
    $other = $side === 'a' ? 'b' : 'a';

    $before = vidaSnapshot($db, $uid[$other]);

    $r = requestR39(
        $clients[$side],
        '/vida.php',
        [
            'csrf_token' => $tokens[$side],
            'accion' => 'guardar_fecha_nacimiento',
            'fecha_nacimiento' => $dates[$side],
            'user_id' => $uid[$other],
        ]
    );

    $own = vidaSnapshot($db, $uid[$side]);

    checkR39(
        in_array($r['status'], [302, 303], true)
        && ($own[0][0]['fecha_nacimiento'] ?? null)
            === $dates[$side],
        "VIDA_{$side}_BIRTHDATE_PERSISTED"
    );

    checkR39(
        vidaSnapshot($db, $uid[$other]) === $before,
        "VIDA_{$side}_FOREIGN_PREFERENCES_UNCHANGED"
    );
}

$idx = 1079;

checkR39(
    vidaRow($db, $uid['a'], $idx) === null
    && vidaRow($db, $uid['b'], $idx) === null,
    'VIDA_MONTH_FIXTURE_EMPTY'
);

$notes = [
    'a' => 'R53_VIDA_A_' . bin2hex(random_bytes(8)),
    'b' => 'R53_VIDA_B_' . bin2hex(random_bytes(8)),
];

foreach (['a', 'b'] as $side) {
    $other = $side === 'a' ? 'b' : 'a';
    $before = vidaSnapshot($db, $uid[$other]);

    $r = vidaPost(
        $clients[$side],
        $tokens[$side],
        'save_note',
        [
            'indice' => $idx,
            'nota' => $notes[$side],
            'user_id' => $uid[$other],
        ]
    );

    $payload = vidaJson($r);
    $row = vidaRow($db, $uid[$side], $idx);

    checkR39(
        $r['status'] === 200
        && ($payload['ok'] ?? false) === true
        && ($row['nota'] ?? null) === $notes[$side],
        "VIDA_{$side}_OWN_NOTE_PERSISTED"
    );

    checkR39(
        vidaSnapshot($db, $uid[$other]) === $before,
        "VIDA_{$side}_FOREIGN_NOTE_UNCHANGED"
    );
}

foreach (['a', 'b'] as $side) {
    $other = $side === 'a' ? 'b' : 'a';

    $r = vidaPost(
        $clients[$side],
        $tokens[$side],
        'detail',
        [
            'indice' => $idx,
            'user_id' => $uid[$other],
        ]
    );

    $payload = vidaJson($r);

    checkR39(
        $r['status'] === 200
        && ($payload['nota'] ?? null) === $notes[$side]
        && !str_contains($r['body'], $notes[$other]),
        "VIDA_{$side}_DETAIL_ISOLATED"
    );

    $r = vidaPost(
        $clients[$side],
        $tokens[$side],
        'list_notes'
    );

    checkR39(
        $r['status'] === 200
        && str_contains($r['body'], $notes[$side])
        && !str_contains($r['body'], $notes[$other]),
        "VIDA_{$side}_NOTES_LIST_ISOLATED"
    );
}

$beforeB = vidaSnapshot($db, $uid['b']);

$r = vidaPost(
    $clients['a'],
    $tokens['a'],
    'toggle',
    ['indice' => $idx]
);

$row = vidaRow($db, $uid['a'], $idx);

checkR39(
    $r['status'] === 200
    && (int)($row['nivel'] ?? -1) === 1
    && ($row['nota'] ?? null) === $notes['a'],
    'VIDA_TOGGLE_PRESERVES_OWN_NOTE'
);

checkR39(
    vidaSnapshot($db, $uid['b']) === $beforeB,
    'VIDA_TOGGLE_PRESERVES_FOREIGN_DATA'
);

$beforeA = vidaSnapshot($db, $uid['a']);
$beforeB = vidaSnapshot($db, $uid['b']);

$invalid = [
    ['MISSING_CSRF', '', $idx, 'invalid', 403],
    ['FOREIGN_CSRF', $tokens['b'], $idx, 'invalid', 403],
    ['NEGATIVE_INDEX', $tokens['a'], -1, 'invalid', 422],
    ['OUTSIDE_INDEX', $tokens['a'], 1080, 'invalid', 422],
    ['LONG_NOTE', $tokens['a'], $idx, str_repeat('x', 501), 422],
];

foreach ($invalid as [$label, $token, $index, $note, $status]) {
    $r = vidaPost(
        $clients['a'],
        $token,
        'save_note',
        [
            'indice' => $index,
            'nota' => $note,
        ]
    );

    checkR39(
        $r['status'] === $status
        && vidaSnapshot($db, $uid['a']) === $beforeA
        && vidaSnapshot($db, $uid['b']) === $beforeB,
        "VIDA_{$label}_REJECTED_AND_PRESERVED"
    );
}

$r = requestR39($clients['a'], '/api/vida.php');

checkR39(
    $r['status'] === 405,
    'VIDA_GET_METHOD_REJECTED'
);

$r = vidaPost(
    $clients['a'],
    $tokens['a'],
    'save_note',
    ['indice' => $idx, 'nota' => '']
);

$row = vidaRow($db, $uid['a'], $idx);

checkR39(
    $r['status'] === 200
    && $row !== null
    && $row['nota'] === null
    && (int)$row['nivel'] === 1,
    'VIDA_CLEAR_NOTE_PRESERVES_MARK'
);

checkR39(
    vidaSnapshot($db, $uid['b']) === $beforeB,
    'VIDA_CLEAR_NOTE_PRESERVES_FOREIGN_DATA'
);

$r = vidaPost(
    $clients['b'],
    $tokens['b'],
    'save_note',
    ['indice' => $idx, 'nota' => '']
);

checkR39(
    $r['status'] === 200
    && vidaRow($db, $uid['b'], $idx) === null,
    'VIDA_EMPTY_UNMARKED_ROW_REMOVED'
);

foreach ($clients as $client) {
    curl_close($client);
}

echo "R53_VIDA_ASSERTIONS=PASS_{$checks}_TESTS\n";
echo "R53_VIDA_TENANT_ISOLATION=PASS\n";
