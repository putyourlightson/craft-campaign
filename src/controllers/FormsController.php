<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\campaign\controllers;

use Craft;
use putyourlightson\campaign\base\BaseMessageController;
use putyourlightson\campaign\Campaign;
use putyourlightson\campaign\elements\ContactElement;
use putyourlightson\campaign\elements\MailingListElement;
use putyourlightson\campaign\helpers\RecaptchaHelper;
use putyourlightson\campaign\helpers\TurnstileHelper;
use putyourlightson\campaign\models\PendingContactModel;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class FormsController extends BaseMessageController
{
    /**
     * @inheritdoc
     */
    protected int|bool|array $allowAnonymous = true;

    /**
     * Subscribes the provided email to a mailing list.
     */
    public function actionSubscribe(): ?Response
    {
        $this->requirePostRequest();
        $this->validateRecaptcha();
        $this->validateTurnstile();

        $mailingList = $this->getMailingListFromParams();
        if ($mailingList === null) {
            throw new NotFoundHttpException(Craft::t('campaign', 'Mailing list not found.'));
        }

        $email = $this->request->getRequiredParam('email');
        if (!is_string($email)) {
            throw new BadRequestHttpException('Invalid email address.');
        }

        $contact = Campaign::$plugin->forms->createAndSubscribeContact($email, null, $mailingList, 'web', $this->request->getReferrer());

        if ($contact->hasErrors()) {
            $modelName = $contact instanceof ContactElement ? 'contact' : 'pendingContact';
            $errors = $contact->getErrors();
            $formModel = $contact instanceof ContactElement ? new ContactElement() : new PendingContactModel();
            $formModel->email = $email;
            $formModel->addErrors($errors);

            return $this->asFailure(
                Craft::t('campaign', 'Couldn’t save contact.'),
                ['modelName' => $modelName, 'errors' => $errors],
                [$modelName => $formModel],
            );
        }

        $message = $mailingList->mailingListType->subscribeVerificationRequired ? Craft::t('campaign', 'Thank you for subscribing to the mailing list. Please check your email for a verification link.') : Craft::t('campaign', 'You have successfully subscribed to the mailing list.');

        if ($this->request->getAcceptsJson()) {
            return $this->asSuccess($message);
        }

        if ($this->request->getBodyParam('redirect')) {
            return $this->redirectToPostedUrl();
        }

        return $this->renderMessageTemplate([
            'title' => $mailingList->mailingListType->subscribeVerificationRequired ? Craft::t('campaign', 'Subscribed') : Craft::t('campaign', 'Subscribe'),
            'message' => $message,
            'mailingList' => $mailingList,
        ], $mailingList->getMailingListType()->subscribeSuccessTemplate);
    }

    /**
     * Unsubscribes the provided email from a mailing list.
     */
    public function actionUnsubscribe(): ?Response
    {
        $this->requirePostRequest();
        $this->validateRecaptcha();
        $this->validateTurnstile();

        $mailingList = $this->getMailingListFromParams();
        if ($mailingList === null) {
            throw new NotFoundHttpException(Craft::t('campaign', 'Mailing list not found.'));
        }

        // Ensure unsubscribing through a form is allowed
        if (!$mailingList->getMailingListType()->unsubscribeFormAllowed) {
            throw new ForbiddenHttpException('Unsubscribing through a form is not allowed for this mailing list.');
        }

        $contact = $this->getContactFromParams();

        // Send verification email
        Campaign::$plugin->forms->sendVerifyUnsubscribeEmail($contact, $mailingList);

        return $this->asSuccess('', redirect: $this->getPostedRedirectUrl());
    }

    /**
     * Unsubscribes the provided email from all mailing lists.
     *
     * @since 3.9.0
     */
    public function actionUnsubscribeAll(): ?Response
    {
        $this->requirePostRequest();
        $this->validateRecaptcha();
        $this->validateTurnstile();

        if (!Campaign::$plugin->settings->unsubscribeAllFormAllowed) {
            throw new ForbiddenHttpException(Craft::t('campaign', 'Unsubscribing from all mailing lists through a form is not allowed.'));
        }

        $contact = $this->getContactFromParams();

        // Send verification email
        Campaign::$plugin->forms->sendVerifyUnsubscribeAllEmail($contact);

        return $this->asSuccess('', redirect: $this->getPostedRedirectUrl());
    }

    /**
     * Updates a contact’s fields and mailing list subscriptions.
     */
    public function actionUpdateContact(): ?Response
    {
        $this->requirePostRequest();
        $this->validateRecaptcha();
        $this->validateTurnstile();

        // Get verified contact
        $contact = $this->getVerifiedContact();

        if ($contact === null) {
            throw new NotFoundHttpException(Craft::t('campaign', 'Contact not found.'));
        }

        // Set the field values using the fields location
        $fieldsLocation = $this->request->getParam('fieldsLocation', 'fields');
        $contact->setFieldValuesFromRequest($fieldsLocation);

        // Save it
        if (!Campaign::$plugin->forms->updateContact($contact)) {
            return $this->asModelFailure($contact, Craft::t('campaign', 'Couldn’t save contact.'), 'contact');
        }

        $mailingLists = $this->request->getBodyParam('mailingList');
        if (is_array($mailingLists)) {
            foreach ($mailingLists as $mailingListId => $subscribed) {
                $this->updateContactSubscription($contact, $mailingListId, $subscribed);
            }
        }

        return $this->asModelSuccess($contact, '', 'contact');
    }

    /**
     * Verifies and subscribes a pending contact to a mailing list.
     */
    public function actionVerifySubscribe(): Response
    {
        // Get pending contact ID
        $pid = $this->request->getParam('pid');

        if ($pid === null) {
            throw new NotFoundHttpException(Craft::t('campaign', 'Invalid verification link.'));
        }

        // Verify pending contact
        $pendingContact = Campaign::$plugin->pendingContacts->verifyPendingContact($pid);

        if ($pendingContact === null) {
            if (!Campaign::$plugin->pendingContacts->getIsPendingContactTrashed($pid)) {
                throw new NotFoundHttpException(Craft::t('campaign', 'Verification link has expired'));
            }

            if ($this->request->getBodyParam('redirect')) {
                return $this->redirectToPostedUrl();
            }

            $mlid = $this->request->getParam('mlid');
            $mailingList = null;

            if ($mlid) {
                $mailingList = Campaign::$plugin->mailingLists->getMailingListById($mlid);
            }

            if ($mailingList) {
                return $this->renderMessageTemplate([
                    'title' => Craft::t('campaign', 'Verified'),
                    'message' => Craft::t('campaign', 'You have successfully verified your email address and subscribed to the mailing list.'),
                    'mailingList' => $mailingList,
                    'contact' => null,
                ], $mailingList->getMailingListType()->subscribeSuccessTemplate);
            } else {
                return $this->renderMessageTemplate([
                    'title' => Craft::t('campaign', 'Verified'),
                    'message' => Craft::t('campaign', 'You have successfully verified your email address and subscribed to the mailing list.'),
                ]);
            }
        }

        // Get contact
        $contact = Campaign::$plugin->contacts->getContactByEmail($pendingContact->email);

        if ($contact === null) {
            throw new NotFoundHttpException(Craft::t('campaign', 'Contact not found.'));
        }

        // Get mailing list
        $mailingList = Campaign::$plugin->mailingLists->getMailingListById($pendingContact->mailingListId);

        if ($mailingList === null) {
            throw new NotFoundHttpException(Craft::t('campaign', 'Mailing list not found.'));
        }

        Campaign::$plugin->forms->subscribeContact($contact, $mailingList, 'web', $pendingContact->source, true);

        if ($this->request->getBodyParam('redirect')) {
            return $this->redirectToPostedUrl($contact);
        }

        return $this->renderMessageTemplate([
            'title' => Craft::t('campaign', 'Verified'),
            'message' => Craft::t('campaign', 'You have successfully verified your email address and subscribed to the mailing list.'),
            'mailingList' => $mailingList,
            'contact' => $contact,
        ], $mailingList->getMailingListType()->subscribeSuccessTemplate);
    }

    /**
     * Verifies and unsubscribes the provided contact from a mailing list.
     */
    public function actionVerifyUnsubscribe(): ?Response
    {
        // Get verified contact
        $contact = $this->getVerifiedContact();

        if ($contact === null) {
            throw new NotFoundHttpException(Craft::t('campaign', 'Contact not found.'));
        }

        // Get mailing list by ID
        $mailingListId = $this->request->getRequiredParam('mlid');
        $mailingList = Campaign::$plugin->mailingLists->getMailingListById($mailingListId);

        if ($mailingList === null) {
            throw new NotFoundHttpException(Craft::t('campaign', 'Mailing list not found.'));
        }

        Campaign::$plugin->forms->unsubscribeContact($contact, $mailingList, 'web', $this->request->getReferrer());

        if ($this->request->getBodyParam('redirect')) {
            return $this->redirectToPostedUrl($contact);
        }

        return $this->renderMessageTemplate([
            'title' => Craft::t('campaign', 'Unsubscribed'),
            'message' => Craft::t('campaign', 'You have successfully unsubscribed from the mailing list.'),
            'mailingList' => $mailingList,
            'contact' => $contact,
        ], $mailingList->getMailingListType()->unsubscribeSuccessTemplate);
    }

    /**
     * Verifies and unsubscribes the provided contact from all mailing lists.
     *
     * @since 3.9.0
     */
    public function actionVerifyUnsubscribeAll(): ?Response
    {
        $contact = $this->getVerifiedContact();

        if ($contact === null) {
            throw new NotFoundHttpException(Craft::t('campaign', 'Contact not found.'));
        }

        Campaign::$plugin->forms->unsubscribeContactFromAllMailingLists($contact, 'web', $this->request->getReferrer());

        if ($this->request->getBodyParam('redirect')) {
            return $this->redirectToPostedUrl($contact);
        }

        return $this->renderMessageTemplate([
            'title' => Craft::t('campaign', 'Unsubscribed'),
            'message' => Craft::t('campaign', 'You have successfully unsubscribed from all mailing lists.'),
            'contact' => $contact,
        ], Campaign::$plugin->settings->unsubscribeAllSuccessTemplate);
    }

    /**
     * Returns a contact from the posted parameters.
     *
     * @since 3.9.0
     */
    private function getContactFromParams(): ContactElement
    {
        $email = $this->request->getRequiredParam('email');
        if (!is_string($email)) {
            throw new BadRequestHttpException('Invalid email address.');
        }

        $contact = Campaign::$plugin->contacts->getContactByEmail($email);

        if ($contact === null) {
            throw new NotFoundHttpException(Craft::t('campaign', 'A contact with that email address could not be found.'));
        }

        return $contact;
    }

    /**
     * Returns a mailing list from the posted parameters.
     */
    private function getMailingListFromParams(): ?MailingListElement
    {
        $mailingListSlug = $this->request->getRequiredBodyParam('mailingList');
        if (!is_string($mailingListSlug)) {
            throw new BadRequestHttpException('Invalid mailing list.');
        }

        $siteId = $this->request->getBodyParam('siteId');

        return Campaign::$plugin->mailingLists->getMailingListBySlug($mailingListSlug, $siteId);
    }

    /**
     * Validates reCAPTCHA, if enabled.
     */
    private function validateRecaptcha(): void
    {
        if (Campaign::$plugin->settings->reCaptcha) {
            $response = $this->request->getParam('g-recaptcha-response');

            if ($response === null) {
                throw new ForbiddenHttpException(Campaign::$plugin->settings->getRecaptchaErrorMessage());
            }

            RecaptchaHelper::validateRecaptcha($response, $this->request->getUserIP());
        }
    }

    /**
     * Validates Turnstile, if enabled.
     */
    private function validateTurnstile(): void
    {
        if (Campaign::$plugin->settings->turnstile) {
            $response = $this->request->getParam('cf-turnstile-response');

            if ($response === null) {
                throw new ForbiddenHttpException(Campaign::$plugin->settings->getTurnstileErrorMessage());
            }

            TurnstileHelper::validate($response, $this->request->getUserIP());
        }
    }

    /**
     * Gets contact by CID, verified by UID.
     */
    private function getVerifiedContact(): ?ContactElement
    {
        $cid = $this->request->getParam('cid');
        $uid = $this->request->getParam('uid');

        if (!is_string($cid) || !is_string($uid)) {
            return null;
        }

        $contact = Campaign::$plugin->contacts->getContactByCid($cid);

        if ($contact === null) {
            return null;
        }

        // Verify UID
        if ($contact->uid !== $uid) {
            return null;
        }

        return $contact;
    }

    /**
     * Updates a contact’s subscription to a mailing list.
     */
    private function updateContactSubscription(ContactElement $contact, int $mailingListId, bool $subscribed): void
    {
        $mailingList = Campaign::$plugin->mailingLists->getMailingListById($mailingListId);
        if ($mailingList === null) {
            return;
        }

        if ($subscribed) {
            Campaign::$plugin->forms->subscribeContact($contact, $mailingList, 'web', $this->request->getReferrer());
        } else {
            Campaign::$plugin->forms->unsubscribeContact($contact, $mailingList, 'web', $this->request->getReferrer());
        }
    }
}
