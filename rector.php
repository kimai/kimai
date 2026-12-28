<?php

declare(strict_types=1);

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Rector\CodeQuality\Rector\Class_\ReturnIteratorInDataProviderRector;
use Rector\CodeQuality\Rector\Empty_\SimplifyEmptyCheckOnEmptyArrayRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\Property\RemoveUselessVarTagRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertCompareOnCountableWithMethodToAssertCountRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertComparisonToSpecificMethodRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertEmptyNullableObjectToAssertInstanceofRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertEqualsToSameRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertNotOperatorRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\AssertTrueFalseToSpecificMethodRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\RemoveExpectAnyFromMockRector;
use Rector\PHPUnit\PHPUnit120\Rector\CallLike\CreateStubOverCreateMockArgRector;
use Rector\PHPUnit\PHPUnit120\Rector\ClassMethod\ExpressionCreateMockToCreateStubRector;
use Rector\PHPUnit\PHPUnit60\Rector\MethodCall\GetMockBuilderGetMockToCreateMockRector;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;
use Rector\TypeDeclaration\Rector\Class_\TypedPropertyFromDocblockSetUpDefinedRector;
use Rector\TypeDeclaration\Rector\ClassLike\OwnClassNameToSelfRector;
use Rector\TypeDeclaration\Rector\ClassLike\OwnClassTypeToSelfRector;
use Rector\TypeDeclaration\Rector\ClassMethod\AddParamTypeBasedOnPHPUnitDataProviderRector;
use Rector\TypeDeclaration\Rector\ClassMethod\AddVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\ClassMethod\NarrowObjectReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnTypeFromReturnNewRector;
use Rector\TypeDeclaration\Rector\Closure\AddClosureVoidReturnTypeWhereNoReturnRector;
use Rector\TypeDeclaration\Rector\Closure\ClosureReturnTypeRector;
use Rector\TypeDeclaration\Rector\FuncCall\AddArrayFunctionClosureParamTypeRector;
use Rector\TypeDeclaration\Rector\Property\TypedPropertyFromAssignsRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withSkip([
        // "@param mixed" widens the type inherited from the generic DataTransformerInterface
        RemoveUselessParamTagRector::class => [
            __DIR__ . '/src/Form/DataTransformer/WebhookEndpointsJsonTransformer.php',
        ],
    ])
    // to enable a rule, uncomment it, run Rector and commit the changes together
    ->withRules([
        // docblocks
        RemoveUselessParamTagRector::class,
        RemoveUselessReturnTagRector::class,
        RemoveUselessVarTagRector::class,
        // code quality
        SimplifyEmptyCheckOnEmptyArrayRector::class,
        // types
        AddArrayFunctionClosureParamTypeRector::class,
        AddArrowFunctionReturnTypeRector::class,
        AddClosureVoidReturnTypeWhereNoReturnRector::class,
        AddParamTypeBasedOnPHPUnitDataProviderRector::class,
        AddVoidReturnTypeWhereNoReturnRector::class,
        ClosureReturnTypeRector::class,
        NarrowObjectReturnTypeRector::class,
        OwnClassNameToSelfRector::class,
        OwnClassTypeToSelfRector::class,
        ReturnIteratorInDataProviderRector::class,
        ReturnTypeFromReturnNewRector::class,
        TypedPropertyFromAssignsRector::class,
        TypedPropertyFromDocblockSetUpDefinedRector::class,
        // tests
        AssertComparisonToSpecificMethodRector::class,
        AssertCompareOnCountableWithMethodToAssertCountRector::class,
        AssertEmptyNullableObjectToAssertInstanceofRector::class,
        AssertEqualsToSameRector::class,
        AssertNotOperatorRector::class,
        AssertTrueFalseToSpecificMethodRector::class,
        CreateStubOverCreateMockArgRector::class,
        ExpressionCreateMockToCreateStubRector::class,
        GetMockBuilderGetMockToCreateMockRector::class,
        RemoveExpectAnyFromMockRector::class,
    ])
    ->withSkip([
        // assertNotSame() is weaker than assertNotEquals(), e.g. it passes on '' and null
        // TODO the block below can be removed with Rector > 2.9.8  - see https://github.com/rectorphp/rector-phpunit/pull/910
        AssertEqualsToSameRector::class => [
            __DIR__ . '/tests/API/InvoiceControllerTest.php',
            __DIR__ . '/tests/API/ProjectControllerTest.php',
            __DIR__ . '/tests/Controller/InvoiceControllerTest.php',
            __DIR__ . '/tests/Controller/ProfileControllerTest.php',
            __DIR__ . '/tests/Controller/Security/PasswordResetControllerTest.php',
            __DIR__ . '/tests/Controller/Security/TwoFactorLoginTest.php',
            __DIR__ . '/tests/Doctrine/UserSecuritySignatureSubscriberTest.php',
            __DIR__ . '/tests/Ldap/LdapManagerTest.php',
            __DIR__ . '/tests/Saml/SamlProviderTest.php',
            __DIR__ . '/tests/Timesheet/TrackingMode/AbstractTrackingModeTestCase.php',
        ],
        // public methods, plugins can extend the repository
        AddVoidReturnTypeWhereNoReturnRector::class => [
            __DIR__ . '/src/Repository/RoleRepository.php',
        ],
    ]);
