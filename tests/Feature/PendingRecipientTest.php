<?php

use craft\helpers\Db;
use putyourlightson\campaign\Campaign;
use putyourlightson\campaign\elements\ContactElement;
use putyourlightson\campaign\elements\SendoutElement;
use putyourlightson\campaign\records\ContactCampaignRecord;
use putyourlightson\campaign\records\ContactMailingListRecord;

/**
 * Tests calculating the pending recipient count of sendouts.
 */

test('A sendout’s pending recipient count equals the sum of its mailing list subscribers', function() {
    $sendout = createSendoutWithSubscribedContact();

    expect(Campaign::$plugin->sendouts->getPendingRecipients($sendout))
        ->toHaveLength(1);
});

test('A mailing list subscriber becomes eligible for a sendout when their contact draft is published', function() {
    $identifier = bin2hex(random_bytes(8));
    $draft = new ContactElement(['email' => "draft-subscriber-$identifier@example.test"]);
    expect(Craft::$app->getDrafts()->saveElementAsDraft($draft))->toBeTrue();

    $mailingList = createMailingList(['slug' => "draft-subscribers-$identifier"]);
    $sendout = createSendout(mailingListIds: [$mailingList->id]);
    $plugin = Campaign::$plugin;
    $plugin->mailingLists->addContactInteraction($draft, $mailingList, 'subscribed');

    expect($plugin->sendouts->getPendingRecipientCount($sendout))
        ->toBe(0)
        ->and($plugin->sendouts->getPendingRecipients($sendout, 100))
        ->toBe([]);

    $contact = createContact();
    $plugin->mailingLists->addContactInteraction($contact, $mailingList, 'subscribed');

    expect(array_column($plugin->sendouts->getPendingRecipients($sendout, 1), 'contactId'))
        ->toBe([$contact->id]);

    Craft::$app->getDrafts()->applyDraft($draft);

    expect($plugin->sendouts->getPendingRecipientCount($sendout))
        ->toBe(2)
        ->and(array_column($plugin->sendouts->getPendingRecipients($sendout), 'contactId'))
        ->toBe([$draft->id, $contact->id]);
});

test('An automated sendout uses the start date as its subscription cutoff before applying the delay', function() {
    $mailingList = createMailingList();
    $sendout = createSendout(mailingListIds: [$mailingList->id], attributes: [
        'sendDate' => new DateTime('@' . (time() - 48 * 3600)),
    ]);
    $sendout->sendoutType = 'automated';
    $sendout->setSchedule(['timeDelay' => 2, 'timeDelayInterval' => 'hours']);

    $eligibleContactIds = [];
    foreach (['-1 hour' => false, '+0 hours' => true, '+47 hours' => false] as $offset => $eligible) {
        $contact = createContact();
        Campaign::$plugin->mailingLists->addContactInteraction($contact, $mailingList, 'subscribed');
        $subscribed = (clone $sendout->sendDate)->modify($offset);
        ContactMailingListRecord::updateAll(['subscribed' => Db::prepareDateForDb($subscribed)], [
            'contactId' => $contact->id,
            'mailingListId' => $mailingList->id,
        ]);
        if ($eligible) {
            $eligibleContactIds[] = $contact->id;
        }
    }

    $recipients = Campaign::$plugin->sendouts->getPendingRecipients($sendout);
    expect(array_column($recipients, 'contactId'))->toBe($eligibleContactIds);
});

test('A sendout’s pending recipient count does not include complained contacts', function() {
    $sendout = createSendoutWithSubscribedContact(attributes: ['complained' => new DateTime()]);

    expect(Campaign::$plugin->sendouts->getPendingRecipientCount($sendout))
        ->toBe(0);
});

test('A sendout’s pending recipient count does not include bounced contacts', function() {
    $sendout = createSendoutWithSubscribedContact(attributes: ['bounced' => new DateTime()]);

    expect(Campaign::$plugin->sendouts->getPendingRecipientCount($sendout))
        ->toBe(0);
});

test('A sendout’s pending recipient count does not include blocked contacts', function() {
    $sendout = createSendoutWithSubscribedContact(attributes: ['blocked' => new DateTime()]);

    expect(Campaign::$plugin->sendouts->getPendingRecipientCount($sendout))
        ->toBe(0);
});

test('A singular sendout only counts and batches eligible pending contacts', function() {
    $sentContact = createContact();
    $sendout = createSendoutWithSubscribedContact($sentContact);
    $sendout->sendoutType = 'singular';
    $firstContact = createContact();
    $secondContact = createContact();
    $blockedContact = createContact(attributes: ['blocked' => new DateTime()]);
    $bouncedContact = createContact(attributes: ['bounced' => new DateTime()]);
    $complainedContact = createContact(attributes: ['complained' => new DateTime()]);
    $trashedContact = createContact();
    $missingContact = createContact();
    $sendout->contactIds = [
        $blockedContact->id,
        $missingContact->id,
        $sentContact->id,
        $secondContact->id,
        $bouncedContact->id,
        $complainedContact->id,
        $trashedContact->id,
        $firstContact->id,
    ];

    Craft::$app->elements->deleteElement($trashedContact);
    Craft::$app->elements->deleteElement($missingContact, true);
    ContactCampaignRecord::updateAll(['sent' => Db::prepareDateForDb(new DateTime())], [
        'sendoutId' => $sendout->id,
        'contactId' => $sentContact->id,
    ]);

    $sendouts = Campaign::$plugin->sendouts;
    expect($sendouts->getPendingRecipientCount($sendout))
        ->toBe(2)
        ->and(array_column($sendouts->getPendingRecipients($sendout), 'contactId'))
        ->toBe([$secondContact->id, $firstContact->id])
        ->and(array_column($sendouts->getPendingRecipients($sendout, 1), 'contactId'))
        ->toBe([$secondContact->id]);
});

// https://github.com/putyourlightson/craft-campaign/issues/523
test('A sendout’s pending recipient mailing list is the first one that is subscribed, regardless of previously subscribe mailing lists', function() {
    $contact = createContact();
    $mailingList1 = createMailingList();
    Campaign::$plugin->mailingLists->addContactInteraction($contact, $mailingList1, 'subscribed');
    Campaign::$plugin->mailingLists->addContactInteraction($contact, $mailingList1, 'unsubscribed');
    $sendout = createSendoutWithSubscribedContact($contact);
    $mailingList2 = $contact->getSubscribedMailingLists()[0];
    $sendout->mailingListIds = [$mailingList1->id, $mailingList2->id];

    $pendingRecipients = Campaign::$plugin->sendouts->getPendingRecipients($sendout);
    expect($pendingRecipients)
        ->toHaveLength(1)
        ->and($pendingRecipients[0]['mailingListId'])
        ->toBe($mailingList2->id);
});

// https://github.com/putyourlightson/craft-campaign/issues/489
test('A sendout matches all selected segments by default', function() {
    $contact1 = createContact();
    $contact2 = createContact();
    $mailingList = createMailingList();
    Campaign::$plugin->mailingLists->addContactInteraction($contact1, $mailingList, 'subscribed');
    Campaign::$plugin->mailingLists->addContactInteraction($contact2, $mailingList, 'subscribed');
    $segment1 = createSegmentMatchingEmail($contact1->email);
    $segment2 = createSegmentMatchingEmail($contact2->email);
    $sendout = createSendout(mailingListIds: [$mailingList->id], attributes: [
        'segmentIds' => [$segment1->id, $segment2->id],
    ]);
    $sendout = SendoutElement::find()->id($sendout->id)->one();

    expect($sendout->segmentMatch)
        ->toBe(SendoutElement::SEGMENT_MATCH_ALL)
        ->and(Campaign::$plugin->sendouts->getPendingRecipients($sendout))
        ->toHaveLength(0);
});

test('A sendout can match any selected segment', function() {
    $contact1 = createContact();
    $contact2 = createContact();
    $mailingList = createMailingList();
    Campaign::$plugin->mailingLists->addContactInteraction($contact1, $mailingList, 'subscribed');
    Campaign::$plugin->mailingLists->addContactInteraction($contact2, $mailingList, 'subscribed');
    $segment1 = createSegmentMatchingEmail($contact1->email);
    $segment2 = createSegmentMatchingEmail($contact1->email);
    $segment3 = createSegmentMatchingEmail($contact2->email);
    $sendout = createSendout(mailingListIds: [$mailingList->id], attributes: [
        'segmentIds' => [$segment1->id, $segment2->id, $segment3->id],
        'segmentMatch' => SendoutElement::SEGMENT_MATCH_ANY,
    ]);

    expect(Campaign::$plugin->sendouts->getPendingRecipients($sendout))
        ->toHaveLength(2);
});

test('Matching any selected segment does not add contacts outside the sendout audience', function() {
    $subscribedContact = createContact();
    $unsubscribedContact = createContact();
    $mailingList = createMailingList();
    Campaign::$plugin->mailingLists->addContactInteraction($subscribedContact, $mailingList, 'subscribed');
    $segment1 = createSegmentMatchingEmail($subscribedContact->email);
    $segment2 = createSegmentMatchingEmail($unsubscribedContact->email);
    $sendout = createSendout(mailingListIds: [$mailingList->id], attributes: [
        'segmentIds' => [$segment1->id, $segment2->id],
        'segmentMatch' => SendoutElement::SEGMENT_MATCH_ANY,
    ]);

    $recipients = Campaign::$plugin->sendouts->getPendingRecipients($sendout);
    expect($recipients)
        ->toHaveLength(1)
        ->and($recipients[0]['contactId'])
        ->toBe($subscribedContact->id);
});
