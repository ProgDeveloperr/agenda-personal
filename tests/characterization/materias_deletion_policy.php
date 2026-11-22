<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2)
    . '/app/Modules/Materias/DeletionPolicy.php';

use Agenda\Modules\Materias\DeletionPolicy;

$GLOBALS['r39_policy_checks'] = 0;

function checkPolicyR39(
    bool $condition,
    string $label
): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }

    $GLOBALS['r39_policy_checks']++;
    echo "PASS: {$label}\n";
}

function expectPolicyExceptionR39(
    callable $operation,
    string $expectedClass,
    string $expectedMessage,
    string $label
): void {
    try {
        $operation();
    } catch (Throwable $error) {
        checkPolicyR39(
            get_class($error) === $expectedClass
            && $error->getMessage() === $expectedMessage,
            $label
        );
        return;
    }

    checkPolicyR39(false, $label);
}

DeletionPolicy::assertIdentifiers(1, 1);
checkPolicyR39(true, 'VALID_IDENTIFIERS');

expectPolicyExceptionR39(
    fn() => DeletionPolicy::assertIdentifiers(0, 1),
    InvalidArgumentException::class,
    'Identificador inválido.',
    'INVALID_OWNER'
);

expectPolicyExceptionR39(
    fn() => DeletionPolicy::assertIdentifiers(1, 0),
    InvalidArgumentException::class,
    'Identificador inválido.',
    'INVALID_SUBJECT'
);

expectPolicyExceptionR39(
    fn() => DeletionPolicy::assertIdentifiers(1, -1),
    InvalidArgumentException::class,
    'Identificador inválido.',
    'NEGATIVE_SUBJECT'
);

DeletionPolicy::assertNoCrossTenantReferences(0);
checkPolicyR39(true, 'NO_FOREIGN_LINKS_ALLOWED');

$crossMessage =
    'Se detectaron referencias de otros usuarios. '
    . 'El borrado fue bloqueado por seguridad.';

expectPolicyExceptionR39(
    fn() => DeletionPolicy::assertNoCrossTenantReferences(1),
    RuntimeException::class,
    $crossMessage,
    'FOREIGN_LINK_REJECTED'
);

expectPolicyExceptionR39(
    fn() => DeletionPolicy::assertNoCrossTenantReferences(-1),
    RuntimeException::class,
    $crossMessage,
    'NONZERO_LINK_COUNT_REJECTED'
);

DeletionPolicy::assertNoLinkedEvents(0);
checkPolicyR39(true, 'NO_EVENTS_ALLOWED');

function expectedEventMessageR39(int $count): string
{
    return 'No se puede eliminar esta materia: tiene ' . $count
        . ' evento(s) académico(s) asociado(s). '
        . 'Eliminá primero esos eventos desde Agenda, '
        . 'o conservá la materia desactivada.';
}

expectPolicyExceptionR39(
    fn() => DeletionPolicy::assertNoLinkedEvents(1),
    InvalidArgumentException::class,
    expectedEventMessageR39(1),
    'ONE_EVENT_REJECTED'
);

expectPolicyExceptionR39(
    fn() => DeletionPolicy::assertNoLinkedEvents(3),
    InvalidArgumentException::class,
    expectedEventMessageR39(3),
    'MULTIPLE_EVENTS_REJECTED'
);

echo "R39_MATERIAS_POLICY=PASS_"
    . $GLOBALS['r39_policy_checks']
    . "_TESTS\n";
