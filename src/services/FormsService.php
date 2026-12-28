<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\campaign\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\web\View;
use putyourlightson\campaign\Campaign;
use putyourlightson\campaign\elements\ContactElement;
use putyourlightson\campaign\elements\MailingListElement;
use putyourlightson\campaign\events\SubscribeContactEvent;
use putyourlightson\campaign\events\UnsubscribeContactEvent;
use putyourlightson\campaign\events\UpdateContactEvent;
use putyourlightson\campaign\helpers\ContactActivityHelper;
use putyourlightson\campaign\helpers\SettingsHelper;
use putyourlightson\campaign\helpers\StringHelper;
use putyourlightson\campaign\models\PendingContactModel;
use Twig\Error\Error;
use yii\validators\EmailValidator;
use yii\web\MethodNotAllowedHttpException;

/**
 * @since 1.10.0
 */
class FormsService extends Component
{
    /**
     * @event SubscribeContactEvent
     */
    public const EVENT_BEFORE_SUBSCRIBE_CONTACT = 'beforeSubscribeContact';

    /**
     * @event SubscribeContactEvent
     */
    public const EVENT_AFTER_SUBSCRIBE_CONTACT = 'afterSubscribeContact';

    /**
     * @event UnsubscribeContactEvent
     */
    public const EVENT_BEFORE_UNSUBSCRIBE_CONTACT = 'beforeUnsubscribeContact';

    /**
     * @event UnsubscribeContactEvent
     */
    public const EVENT_AFTER_UNSUBSCRIBE_CONTACT = 'afterUnsubscribeContact';

    /**
     * @event UpdateContactEvent
     */
    public const EVENT_BEFORE_UPDATE_CONTACT = 'beforeUpdateContact';

    /**
     * @event UpdateContactEvent
     */
    public const EVENT_AFTER_UPDATE_CONTACT = 'afterUpdateContact';

    /**
     * Sends a verify subscribe email.
     */
    public function sendVerifySubscribeEmail(PendingContactModel $pendingContact, MailingListElement $mailingList): bool
    {
        // Set the current site from the mailing list's site ID
        Craft::$app->getSites()->setCurrentSite($mailingList->siteId);

        $path = Craft::$app->getConfig()->getGeneral()->actionTrigger . '/campaign/forms/verify-subscribe';
        $url = UrlHelper::siteUrl($path, [
            'pid' => $pendingContact->pid,
            'mlid' => $mailingList->id,
        ]);

        $subject = Craft::t('campaign', 'Verify your email address');
        $bodyText = Craft::t('campaign', 'Thank you for subscribing to the mailing list. Please verify your email address by clicking on the following link:');
        $htmlBody = $bodyText . '<br>' . Html::a($url, $url);
        $plaintextBody = $bodyText . PHP_EOL . $url;

        // Get subject from setting if defined
        $subject = $mailingList->mailingListType->subscribeVerificationEmailSubject ?: $subject;

        // Get body from template if defined
        if ($mailingList->mailingListType->subscribeVerificationEmailTemplate) {
            try {
                $htmlBody = Craft::$app->getView()->renderTemplate(
                    $mailingList->mailingListType->subscribeVerificationEmailTemplate,
                    [
                        'message' => $bodyText,
                        'url' => $url,
                        'mailingList' => $mailingList,
                        'pendingContact' => $pendingContact,
                    ],
                    View::TEMPLATE_MODE_SITE,
                );
                $plaintextBody = StringHelper::htmlToPlaintext($htmlBody);
            } catch (Error) {
            }
        }

        return $this->sendEmail($pendingContact->email, $subject, $htmlBody, $plaintextBody, $mailingList->siteId);
    }

    /**
     * Sends a verify unsubscribe email.
     */
    public function sendVerifyUnsubscribeEmail(ContactElement $contact, MailingListElement $mailingList): bool
    {
        // Set the current site from the mailing list's site ID
        Craft::$app->getSites()->setCurrentSite($mailingList->siteId);

        $path = Craft::$app->getConfig()->getGeneral()->actionTrigger . '/campaign/forms/verify-unsubscribe';
        $params = [
            'cid' => $contact->cid,
            'uid' => $contact->uid,
            'mlid' => $mailingList->id,
        ];
        $url = UrlHelper::siteUrl($path, $params);

        $subject = Craft::t('campaign', 'Verify unsubscribe');
        $bodyText = Craft::t('campaign', 'Please verify that you would like to unsubscribe from the mailing list by clicking on the following link:');
        $htmlBody = $bodyText . '<br>' . Html::a($url, $url);
        $plaintextBody = $bodyText . PHP_EOL . $url;

        // Get subject from setting if defined
        $subject = $mailingList->mailingListType->unsubscribeVerificationEmailSubject ?: $subject;

        // Get body from template if defined
        if ($mailingList->mailingListType->unsubscribeVerificationEmailTemplate) {
            try {
                $htmlBody = Craft::$app->getView()->renderTemplate(
                    $mailingList->mailingListType->unsubscribeVerificationEmailTemplate,
                    [
                        'message' => $bodyText,
                        'url' => $url,
                        'mailingList' => $mailingList,
                        'contact' => $contact,
                    ],
                    View::TEMPLATE_MODE_SITE,
                );
            } catch (Error) {
            }
        }

        return $this->sendEmail($contact->email, $subject, $htmlBody, $plaintextBody, $mailingList->siteId);
    }

    /**
     * Sends a verify unsubscribe from all mailing lists email.
     *
     * @since 3.9.0
     */
    public function sendVerifyUnsubscribeAllEmail(ContactElement $contact): bool
    {
        $path = Craft::$app->getConfig()->getGeneral()->actionTrigger . '/campaign/forms/verify-unsubscribe-all';
        $url = UrlHelper::siteUrl($path, [
            'cid' => $contact->cid,
            'uid' => $contact->uid,
        ]);

        $subject = Craft::t('campaign', 'Verify unsubscribe');
        $bodyText = Craft::t('campaign', 'Please verify that you would like to unsubscribe from all mailing lists by clicking on the following link:');
        $htmlBody = $bodyText . '<br>' . Html::a($url, $url);
        $plaintextBody = $bodyText . PHP_EOL . $url;
        $siteId = Craft::$app->getSites()->getCurrentSite()->id;

        return $this->sendEmail($contact->email, $subject, $htmlBody, $plaintextBody, $siteId);
    }

    /**
     * Creates and subscribes a contact, with verification if enabled on the mailing list type.
     *
     * @since 2.1.0
     */
    public function createAndSubscribeContact(string $email, array|null $fieldValues, MailingListElement $mailingList, string $sourceType = null, string $source = null): ContactElement|PendingContactModel
    {
        $newContact = new ContactElement(['email' => $email]);
        $emailValidator = new EmailValidator();
        $emailValidator->validateAttribute($newContact, 'email');
        if ($newContact->hasErrors()) {
            return $newContact;
        }

        $contact = Campaign::$plugin->contacts->getContactByEmail($email) ?? $newContact;

        // Disallow if blocked
        if ($contact->blocked !== null) {
            throw new MethodNotAllowedHttpException(Craft::t('campaign', 'This email address is blocked from subscribing.'));
        }

        // Set field values if provided, falling back to request parameters
        if ($fieldValues === null) {
            $contact->setFieldValuesFromRequest('fields');
        } else {
            $contact->setFieldValues($fieldValues);
        }

        $contact->setScenario(Element::SCENARIO_LIVE);
        $source = $this->getTruncatedSource($source);

        // If subscribe verification required
        if ($mailingList->getMailingListType()->subscribeVerificationRequired) {
            // Mock before save so we can validate the contact
            $contact->beforeSave(true);

            // Validate the contact
            if (!$contact->validate()) {
                return $contact;
            }

            // Create pending contact
            $pendingContact = new PendingContactModel();
            // Send verification to the stored address if the lookup found an existing contact.
            $pendingContact->email = $contact->email;
            $pendingContact->mailingListId = $mailingList->id;
            $pendingContact->source = $source;
            $pendingContact->fieldData = $contact->getSerializedFieldValues();

            // Save pending contact
            if (!Campaign::$plugin->pendingContacts->savePendingContact($pendingContact)) {
                return $pendingContact;
            }

            // Send verification email
            Campaign::$plugin->forms->sendVerifySubscribeEmail($pendingContact, $mailingList);
        } else {
            // Save contact
            if (!Craft::$app->getElements()->saveElement($contact)) {
                return $contact;
            }

            $this->subscribeContact($contact, $mailingList, $sourceType, $source);
        }

        return $contact;
    }

    /**
     * Subscribes a contact.
     */
    public function subscribeContact(ContactElement $contact, MailingListElement $mailingList, string $sourceType = null, string $source = null, bool $verified = null): void
    {
        $sourceType = $sourceType ?? '';
        $source = $this->getTruncatedSource($source);
        $verified = $verified ?? false;

        // Fire a before event
        if ($this->hasEventHandlers(self::EVENT_BEFORE_SUBSCRIBE_CONTACT)) {
            $this->trigger(self::EVENT_BEFORE_SUBSCRIBE_CONTACT, new SubscribeContactEvent([
                'contact' => $contact,
                'mailingList' => $mailingList,
                'sourceType' => $sourceType,
                'source' => $source,
            ]));
        }

        Campaign::$plugin->mailingLists->addContactInteraction($contact, $mailingList, 'subscribed', $sourceType, $source, $verified);

        // Update contact activity
        ContactActivityHelper::updateContactActivity($contact);

        // Fire an after event
        if ($this->hasEventHandlers(self::EVENT_AFTER_SUBSCRIBE_CONTACT)) {
            $this->trigger(self::EVENT_AFTER_SUBSCRIBE_CONTACT, new SubscribeContactEvent([
                'contact' => $contact,
                'mailingList' => $mailingList,
                'sourceType' => $sourceType,
                'source' => $source,
            ]));
        }
    }

    /**
     * Unsubscribes a contact.
     */
    public function unsubscribeContact(ContactElement $contact, MailingListElement $mailingList, string $sourceType = null, string $source = null): void
    {
        $sourceType = $sourceType ?? '';
        $source = $source ?? '';

        // Fire a before event
        if ($this->hasEventHandlers(self::EVENT_BEFORE_UNSUBSCRIBE_CONTACT)) {
            $this->trigger(self::EVENT_BEFORE_UNSUBSCRIBE_CONTACT, new UnsubscribeContactEvent([
                'contact' => $contact,
                'mailingList' => $mailingList,
            ]));
        }

        Campaign::$plugin->mailingLists->addContactInteraction($contact, $mailingList, 'unsubscribed', $sourceType, $source);

        // Fire an after event
        if ($this->hasEventHandlers(self::EVENT_AFTER_UNSUBSCRIBE_CONTACT)) {
            $this->trigger(self::EVENT_AFTER_UNSUBSCRIBE_CONTACT, new UnsubscribeContactEvent([
                'contact' => $contact,
                'mailingList' => $mailingList,
            ]));
        }

        // Update contact activity
        ContactActivityHelper::updateContactActivity($contact);
    }

    /**
     * Unsubscribes a contact from all mailing lists.
     *
     * @since 3.9.0
     */
    public function unsubscribeContactFromAllMailingLists(ContactElement $contact, string $sourceType = null, string $source = null): void
    {
        foreach ($contact->getSubscribedMailingLists() as $mailingList) {
            $this->unsubscribeContact($contact, $mailingList, $sourceType, $source);
        }
    }

    /**
     * Updates a contact.
     */
    public function updateContact(ContactElement $contact): bool
    {
        // Fire a before event
        if ($this->hasEventHandlers(self::EVENT_BEFORE_UPDATE_CONTACT)) {
            $this->trigger(self::EVENT_BEFORE_UPDATE_CONTACT, new UpdateContactEvent([
                'contact' => $contact,
            ]));
        }

        if (!Craft::$app->getElements()->saveElement($contact)) {
            return false;
        }

        // Update contact activity
        ContactActivityHelper::updateContactActivity($contact);

        // Fire an after event
        if ($this->hasEventHandlers(self::EVENT_AFTER_UPDATE_CONTACT)) {
            $this->trigger(self::EVENT_AFTER_UPDATE_CONTACT, new UpdateContactEvent([
                'contact' => $contact,
            ]));
        }

        return true;
    }

    /**
     * Sends an email to a contact.
     */
    public function sendEmail(string $email, string $subject, string $htmlBody, string $plaintextBody, int $siteId): bool
    {
        // Get from name and email
        $fromNameEmail = SettingsHelper::getFromNameEmail($siteId);

        // Create message using the mailer for verification emails
        $mailer = SettingsHelper::getMailerForVerificationEmails();
        $message = $mailer->compose()
            ->setFrom([$fromNameEmail['email'] => $fromNameEmail['name']])
            ->setTo($email)
            ->setSubject($subject)
            ->setHtmlBody($htmlBody)
            ->setTextBody($plaintextBody);

        if ($fromNameEmail['replyTo']) {
            $message->setReplyTo($fromNameEmail['replyTo']);
        }

        return $mailer->send($message);
    }

    /**
     * Returns a truncated source if longer than the allowed length.
     */
    private function getTruncatedSource(?string $source): string
    {
        if ($source === null) {
            return '';
        }

        $suffix = '...';

        return StringHelper::truncate($source, 255 - strlen($suffix), $suffix);
    }
}
