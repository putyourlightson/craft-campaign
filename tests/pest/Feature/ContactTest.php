<?php

use putyourlightson\campaign\Campaign;

/**
 * Tests properties of contacts.
 */

test('A contact lookup by CID requires an exact match', function() {
    $contact = createContact();
    $contacts = Campaign::$plugin->contacts;

    expect($contacts->getContactByCid($contact->cid)?->id)->toBe($contact->id)
        ->and($contacts->getContactByCid(strtoupper($contact->cid)))->toBeNull()
        ->and($contacts->getContactByCid($contact->cid . ' '))->toBeNull();
});

test('A lookup by email preserves the trashed contact filter', function() {
    $contact = createContact('sales*desk@example.test');
    createContact('sales-help-desk@example.test');
    $contacts = Campaign::$plugin->contacts;

    expect($contacts->getContactByEmail($contact->email)?->id)->toBe($contact->id)
        ->and($contacts->getContactByEmail($contact->email, true))->toBeNull();

    Craft::$app->elements->deleteElement($contact);

    expect($contacts->getContactByEmail($contact->email))->toBeNull()
        ->and($contacts->getContactByEmail($contact->email, true)?->id)->toBe($contact->id);
});

test('A contact with the same email address as another contact cannot be saved', function() {
    $contact1 = createContact();
    $contact2 = createContact($contact1->email);

    expect($contact2->hasErrors('email'))
        ->toBeTrue();
});

test('A contact with the same email address as a soft-deleted contact can be saved', function() {
    $contact1 = createContact();
    Craft::$app->elements->deleteElement($contact1);
    $contact2 = createContact($contact1->email);

    expect($contact2->hasErrors())
        ->toBeFalse();
});
