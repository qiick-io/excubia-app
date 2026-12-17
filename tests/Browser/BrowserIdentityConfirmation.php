<?php

declare(strict_types=1);

use Pest\Browser\Support\Selector;

require_once __DIR__.'/../Support/IdentityConfirmation.php';

/** Complete the shared password prompt, on its own page or over a submitted draft. */
function confirmBrowserIdentity(mixed $page, bool $isDialog = true, string $value = 'password'): mixed
{
    $passwordInput = 'input[autocomplete="current-password"]';
    $form = ($isDialog ? '[role="alertdialog"] ' : '').'form:has('.$passwordInput.')';
    $password = $form.' '.$passwordInput;
    $page->assertVisible($password);
    $id = $page->page()->locator($password)->getAttribute('id');
    expect($id)->not->toBeNull();
    $currentPrompt = '[id="'.addcslashes($id, '"\\').'"]';
    $page->fill($currentPrompt, $value)
        ->click('form:has('.$currentPrompt.') button[type="submit"]');
    $page->page()->locator($currentPrompt)->waitFor(['state' => 'detached']);

    return $page;
}

function confirmBrowserTwoFactorSetup(mixed $page): mixed
{
    confirmBrowserIdentity($page); // Enable the pending enrollment.
    confirmBrowserIdentity($page); // Read its QR code.

    return confirmBrowserIdentity($page); // Read its manual setup key.
}

function chooseBrowserPassword(mixed $page): mixed
{
    return $page
        ->click(Selector::getByRoleSelector('button', ['name' => 'Use another method', 'exact' => true]))
        ->click(Selector::getByRoleSelector('button', ['name' => 'Current password', 'exact' => true]));
}
