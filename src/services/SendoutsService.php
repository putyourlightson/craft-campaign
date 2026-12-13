<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\campaign\services;

use Craft;
use craft\base\Component;
use craft\db\Table;
use craft\helpers\App;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Queue;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\mail\Message;
use DateTime;
use DOMDocument;
use putyourlightson\campaign\Campaign;
use putyourlightson\campaign\elements\ContactElement;
use putyourlightson\campaign\elements\MailingListElement;
use putyourlightson\campaign\elements\SendoutElement;
use putyourlightson\campaign\events\SendoutEmailEvent;
use putyourlightson\campaign\jobs\SendoutJob;
use putyourlightson\campaign\models\AutomatedScheduleModel;
use putyourlightson\campaign\records\ContactCampaignRecord;
use putyourlightson\campaign\records\ContactMailingListRecord;
use putyourlightson\campaign\records\ContactRecord;
use putyourlightson\campaign\records\LinkRecord;
use putyourlightson\campaign\records\SendoutRecord;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Twig\Error\Error;
use yii\base\Event;
use yii\db\ActiveQuery;
use yii\mail\MessageInterface;

class SendoutsService extends Component
{
    /**
     * @event SendoutEvent
     */
    public const EVENT_BEFORE_SEND = 'beforeSend';

    /**
     * @event SendoutEvent
     */
    public const EVENT_AFTER_SEND = 'afterSend';

    /**
     * @event SendoutEmailEvent
     */
    public const EVENT_BEFORE_SEND_EMAIL = 'beforeSendEmail';

    /**
     * @event SendoutEmailEvent
     */
    public const EVENT_AFTER_SEND_EMAIL = 'afterSendEmail';

    /**
     * @var array
     */
    private array $mailingLists = [];

    /**
     * @var array
     */
    private array $links = [];

    /**
     * Returns a sendout by ID.
     */
    public function getSendoutById(int $sendoutId): ?SendoutElement
    {
        /** @var SendoutElement|null */
        return SendoutElement::find()
            ->id($sendoutId)
            ->site('*')
            ->status(null)
            ->one();
    }

    /**
     * Returns a sendout by SID.
     */
    public function getSendoutBySid(string $sid): ?SendoutElement
    {
        if (!$sid) {
            return null;
        }

        $sendoutId = SendoutRecord::find()
            ->select(['id'])
            ->where(['sid' => $sid])
            ->scalar();

        if ($sendoutId === null) {
            return null;
        }

        return $this->getSendoutById($sendoutId);
    }

    /**
     * Returns the sendout’s pending recipients.
     */
    public function getPendingRecipients(SendoutElement $sendout, int $limit = null): array
    {
        if ($sendout->sendoutType == 'automated') {
            return $this->getPendingRecipientsAutomated($sendout, $limit);
        }

        if ($sendout->sendoutType == 'singular') {
            return $this->getPendingRecipientsSingular($sendout, $limit);
        }

        return $this->getPendingRecipientsStandard($sendout, $limit);
    }

    /**
     * Returns the number of pending recipients.
     */
    public function getPendingRecipientCount(SendoutElement $sendout): int
    {
        if ($sendout->sendoutType === 'regular' || $sendout->sendoutType === 'scheduled') {
            return ContactElement::find()
                ->id($this->getPendingRecipientsStandardIds($sendout))
                ->count();
        }

        return count($this->getPendingRecipients($sendout));
    }

    /**
     * Queues pending sendouts.
     */
    public function queuePendingSendouts(): int
    {
        $count = 0;
        $now = new DateTime();

        // Get sites to loop through, so we can ensure that we get all sendouts.
        $sites = Craft::$app->getSites()->getAllSites();

        foreach ($sites as $site) {
            // Find pending sendouts whose send date is in the past.
            $sendouts = SendoutElement::find()
                ->site($site)
                ->status(SendoutElement::STATUS_PENDING)
                ->where(Db::parseDateParam('sendDate', $now, '<='))
                ->all();

            /** @var SendoutElement $sendout */
            foreach ($sendouts as $sendout) {
                if ($sendout->getCanSendNow()) {
                    Queue::push(
                        job: new SendoutJob([
                            'sendoutId' => $sendout->id,
                            'title' => $sendout->title,
                        ]),
                        priority: Campaign::$plugin->settings->sendoutJobPriority,
                        ttr: Campaign::$plugin->settings->sendoutJobTtr,
                        queue: Campaign::$plugin->queue,
                    );

                    $sendout->sendStatus = SendoutElement::STATUS_QUEUED;
                    $this->updateSendoutRecord($sendout, ['sendStatus']);
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Sends a test.
     */
    public function sendTest(SendoutElement $sendout, ContactElement $contact): bool
    {
        // Get campaign
        $campaign = $sendout->getCampaign();

        if ($campaign === null) {
            return false;
        }

        // Set the current site from the sendout’s site ID
        Craft::$app->getSites()->setCurrentSite($sendout->siteId);

        // Get body, catching template rendering errors
        try {
            $htmlBody = $campaign->getHtmlBody($contact, $sendout);
            $plaintextBody = $campaign->getPlaintextBody($contact, $sendout);
        } /** @noinspection PhpRedundantCatchClauseInspection */
        catch (Error) {
            Campaign::$plugin->log('Testing of the sendout “{title}” failed due to a Twig error when rendering the template.', [
                'title' => $sendout->title,
            ]);

            return false;
        }

        // Convert links in HTML body
        $htmlBody = $this->convertLinks($htmlBody, $contact, $sendout);

        // Compose and send message
        $mailer = Campaign::$plugin->mailer;
        $message = $mailer->compose()
            ->setFrom([$sendout->fromEmail => $sendout->fromName])
            ->setTo($contact->email)
            ->setSubject('[Test] ' . $sendout->subject)
            ->setHtmlBody($htmlBody)
            ->setTextBody($plaintextBody);

        if ($sendout->replyToEmail) {
            $message->setReplyTo($sendout->replyToEmail);
        }

        return $mailer->send($message);
    }

    /**
     * Sends an email.
     */
    public function sendEmail(SendoutElement $sendout, ContactElement $contact, int $mailingListId = null): void
    {
        if ($sendout->getIsSendable() === false) {
            return;
        }

        if ($contact->canReceiveEmail() === false) {
            return;
        }

        // Get campaign
        $campaign = $sendout->getCampaign();

        if ($campaign === null || !$campaign->hasSendableStatus()) {
            $sendout->sendStatus = SendoutElement::STATUS_FAILED;
            $this->updateSendoutRecord($sendout, ['sendStatus']);

            Campaign::$plugin->log('Sending of the sendout “{title}” failed due to the campaign no longer being available or sendable.', [
                'title' => $sendout->title,
            ]);

            return;
        }

        /** @var ContactCampaignRecord|null $contactCampaignRecord */
        $contactCampaignRecord = ContactCampaignRecord::find()
            ->where([
                'contactId' => $contact->id,
                'sendoutId' => $sendout->id,
            ])
            ->one();

        if ($contactCampaignRecord === null) {
            $contactCampaignRecord = new ContactCampaignRecord();
            $contactCampaignRecord->contactId = $contact->id;
            $contactCampaignRecord->sendoutId = $sendout->id;
        } elseif ($contactCampaignRecord->sent !== null) {
            // Ensure this is a recurring sendout that can be sent to contacts multiple times
            $schedule = $sendout->getSchedule();

            if (!($sendout->sendoutType == 'recurring' && $schedule->canSendToContactsMultipleTimes)) {
                return;
            }

            $now = new DateTime();

            // Ensure not already sent today
            if ($contactCampaignRecord->sent > $now->format('Y-m-d')) {
                return;
            }
        }

        $contactCampaignRecord->campaignId = $campaign->id;
        $contactCampaignRecord->mailingListId = $mailingListId;

        $mailingList = $mailingListId ? $this->getMailingListById($mailingListId) : null;

        // Get body, catching template rendering errors
        try {
            $htmlBody = $campaign->getHtmlBody($contact, $sendout, $mailingList);
            $plaintextBody = $campaign->getPlaintextBody($contact, $sendout, $mailingList);
        } /** @noinspection PhpRedundantCatchClauseInspection */
        catch (Error) {
            $sendout->sendStatus = SendoutElement::STATUS_FAILED;
            $this->updateSendoutRecord($sendout, ['sendStatus']);

            Campaign::$plugin->log('Sending of the sendout “{title}” failed due to a Twig error when rendering the template.', [
                'title' => $sendout->title,
            ]);

            return;
        }

        // Convert links in HTML body
        $htmlBody = $this->convertLinks($htmlBody, $contact, $sendout);

        // Add tracking image to HTML body
        $path = Craft::$app->getConfig()->getGeneral()->actionTrigger . '/campaign/t/open';
        $trackingImageUrl = UrlHelper::siteUrl($path, ['cid' => $contact->cid, 'sid' => $sendout->sid]);
        $htmlBody .= '<img src="' . $trackingImageUrl . '" width="1" height="1" alt="" />';

        // If test mode is enabled then use file transport instead of sending emails
        if (Campaign::$plugin->settings->testMode) {
            Campaign::$plugin->mailer->useFileTransport = true;
        }

        /** @var Message $message */
        $message = Campaign::$plugin->mailer->compose();

        if (Campaign::$plugin->settings->addOneClickUnsubscribeHeaders) {
            // Use the one-click unsubscribe controller action.
            $oneClickUnsubscribeUrl = str_replace('campaign/t/unsubscribe', 'campaign/t/one-click-unsubscribe', $contact->getUnsubscribeUrl($sendout));

            // https://www.rfc-editor.org/rfc/rfc8058
            $message->setHeader('List-Unsubscribe', '<' . $oneClickUnsubscribeUrl . '>')
                ->setHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }

        $message->setFrom([$sendout->fromEmail => $sendout->fromName])
            ->setTo($contact->email)
            ->setSubject($sendout->subject)
            ->setHtmlBody($htmlBody)
            ->setTextBody($plaintextBody);

        if ($sendout->replyToEmail) {
            $message->setReplyTo($sendout->replyToEmail);
        }

        // Fire a before event
        $event = new SendoutEmailEvent([
            'sendout' => $sendout,
            'contact' => $contact,
            'message' => $message,
        ]);
        $this->trigger(self::EVENT_BEFORE_SEND_EMAIL, $event);

        if (!$event->isValid) {
            return;
        }

        $success = $this->sendMessage($message);

        if ($success) {
            // Update recipients and last sent
            $sendout->recipients++;
            $sendout->lastSent = new DateTime();

            $this->updateSendoutRecord($sendout, ['recipients', 'lastSent']);
        } else {
            $contactCampaignRecord->failed = new DateTime();
            $lastException = Campaign::$plugin->mailer->lastException;

            // A `406 Not Acceptable` response from the server indicates an invalid contact.
            // https://postmarkapp.com/developer/api/overview#error-codes
            if (
                $lastException instanceof HttpTransportException
                && $lastException->getResponse()->getStatusCode() === 406
            ) {
                Campaign::$plugin->webhook->bounce($contact);
            } else {
                $sendout->failures++;

                if (!is_array($sendout->failedContactIds)) {
                    $sendout->failedContactIds = [];
                }
                $sendout->failedContactIds[] = $contact->id;

                if ($sendout->failures >= Campaign::$plugin->settings->maxSendFailuresAllowed) {
                    $sendout->sendStatus = SendoutElement::STATUS_FAILED;
                }

                $this->updateSendoutRecord($sendout, ['failures', 'failedContactIds', 'sendStatus']);

                Campaign::$plugin->log('Sending of the sendout “{title}” to {email} failed after {sendAttempts} send attempt(s). Please check that your Campaign email settings are correctly configured and check the error in the Craft log.', [
                    'title' => $sendout->title,
                    'email' => $contact->email,
                    'sendAttempts' => Campaign::$plugin->settings->maxSendAttempts,
                ]);
            }
        }

        $contactCampaignRecord->sent = new DateTime();
        $contactCampaignRecord->save();

        // Fire an after event
        if ($this->hasEventHandlers(self::EVENT_AFTER_SEND_EMAIL)) {
            $this->trigger(self::EVENT_AFTER_SEND_EMAIL, new SendoutEmailEvent([
                'sendout' => $sendout,
                'contact' => $contact,
                'message' => $message,
                'success' => $success,
            ]));
        }
    }

    /**
     * Sends a notification.
     */
    public function sendNotification(SendoutElement $sendout): void
    {
        if ($sendout->sendStatus != SendoutElement::STATUS_SENT &&
            $sendout->sendStatus != SendoutElement::STATUS_FAILED
        ) {
            return;
        }

        $notificationEmailAddresses = $sendout->getNotificationEmailAddresses();

        if (empty($notificationEmailAddresses)) {
            return;
        }

        $variables = [
            'title' => $sendout->title,
            'emailSettingsUrl' => UrlHelper::cpUrl('campaign/settings/email'),
            'sendoutUrl' => $sendout->getCpEditUrl(),
            'sendAttempts' => Campaign::$plugin->settings->maxSendAttempts,
        ];

        if ($sendout->sendStatus == SendoutElement::STATUS_SENT) {
            $subject = Craft::t('campaign', 'Sending completed: {title}', $variables);
            $htmlBody = Craft::t('campaign', 'Sending of the sendout “<a href="{sendoutUrl}">{title}</a>” has been successfully completed!', $variables);
            $plaintextBody = Craft::t('campaign', 'Sending of the sendout “{title}” [{sendoutUrl}] has been successfully completed!', $variables);
        } else {
            $subject = Craft::t('campaign', 'Sending failed: {title}', $variables);
            $htmlBody = Craft::t('campaign', 'Sending of the sendout “<a href="{sendoutUrl}">{title}</a>” failed after {sendAttempts} send attempt(s). Please check that your <a href="{emailSettingsUrl}">Campaign email settings</a> are correctly configured and check the error in the Craft log.', $variables);
            $plaintextBody = Craft::t('campaign', 'Sending of the sendout “{title}” [{sendoutUrl}] failed after {sendAttempts} send attempt(s). Please check that your Campaign email settings [{emailSettingsUrl}] are correctly configured and check the error in the Craft log.', $variables);
        }

        // Compose and send message
        $mailer = Campaign::$plugin->mailer;
        $message = $mailer->compose()
            ->setFrom([$sendout->fromEmail => $sendout->fromName])
            ->setTo($notificationEmailAddresses)
            ->setSubject($subject)
            ->setHtmlBody($htmlBody)
            ->setTextBody($plaintextBody);

        $mailer->send($message);
    }

    /**
     * Prepares sending.
     */
    public function prepareSending(SendoutElement $sendout, ?int $batch = null): void
    {
        if ($sendout->sendStatus !== SendoutElement::STATUS_SENDING) {
            $sendout->sendStatus = SendoutElement::STATUS_SENDING;

            $this->updateSendoutRecord($sendout, ['sendStatus']);
        }

        // Set the current site from the sendout’s site ID
        Craft::$app->getSites()->setCurrentSite($sendout->siteId);

        if ($batch !== null) {
            Campaign::$plugin->log('Sending batch {batch} of sendout “{title}”.', [
                'batch' => $batch,
                'title' => $sendout->title,
            ]);
        }
    }

    /**
     * Finalises sending.
     */
    public function finaliseSending(SendoutElement $sendout): void
    {
        if ($sendout->sendStatus != SendoutElement::STATUS_FAILED) {
            if ($sendout->sendStatus == SendoutElement::STATUS_SENDING) {
                $sendout->sendStatus = SendoutElement::STATUS_SENT;
            }

            // Update send status to pending if automated or recurring or not fully complete
            if ($sendout->sendoutType == 'automated' ||
                $sendout->sendoutType == 'recurring' ||
                $this->getPendingRecipientCount($sendout) > 0
            ) {
                $sendout->sendStatus = SendoutElement::STATUS_PENDING;
            }

            Campaign::$plugin->log('Sending of sendout “{title}” completed.', [
                'title' => $sendout->title,
            ]);
        }

        $campaign = $sendout->getCampaign();

        if ($campaign !== null) {
            // Update HTML and plaintext body
            $contact = new ContactElement();
            $sendout->htmlBody = $campaign->getHtmlBody($contact, $sendout);
            $sendout->plaintextBody = $campaign->getPlaintextBody($contact, $sendout);

            if (Craft::$app->getDb()->getIsMysql()) {
                // Encode any 4-byte UTF-8 characters
                $sendout->htmlBody = StringHelper::encodeMb4($sendout->htmlBody);
                $sendout->plaintextBody = StringHelper::encodeMb4($sendout->plaintextBody);
            }
        }

        $this->updateSendoutRecord($sendout, ['sendStatus', 'htmlBody', 'plaintextBody']);

        // Update campaign recipients
        $recipients = ContactCampaignRecord::find()
            ->where(['campaignId' => $campaign->id])
            ->count();

        $campaign->recipients = $recipients;

        Craft::$app->getElements()->saveElement($campaign, false);

        // Send notification email
        $this->sendNotification($sendout);
    }

    /**
     * Pauses a sendout.
     */
    public function pauseSendout(SendoutElement $sendout): bool
    {
        if (!$sendout->getIsPausable()) {
            return false;
        }

        $sendout->sendStatus = SendoutElement::STATUS_PAUSED;

        return $this->updateSendoutRecord($sendout, ['sendStatus']);
    }

    /**
     * Cancels a sendout.
     */
    public function cancelSendout(SendoutElement $sendout): bool
    {
        if (!$sendout->getIsCancellable()) {
            return false;
        }

        $sendout->sendStatus = SendoutElement::STATUS_CANCELLED;

        return $this->updateSendoutRecord($sendout, ['sendStatus']);
    }

    /**
     * Deletes a sendout.
     */
    public function deleteSendout(SendoutElement $sendout): bool
    {
        if (!$sendout->getIsDeletable()) {
            return false;
        }

        return Craft::$app->getElements()->deleteElement($sendout);
    }

    /**
     * Returns a mailing list by ID.
     */
    private function getMailingListById(int $mailingListId): MailingListElement
    {
        if (!empty($this->mailingLists[$mailingListId])) {
            return $this->mailingLists[$mailingListId];
        }

        $this->mailingLists[$mailingListId] = Campaign::$plugin->mailingLists->getMailingListById($mailingListId);

        return $this->mailingLists[$mailingListId];
    }

    /**
     * Returns excluded mailing list recipients query.
     */
    private function getExcludedMailingListRecipientsQuery(SendoutElement $sendout): ActiveQuery
    {
        return ContactMailingListRecord::find()
            ->select(['contactId'])
            ->where([
                'mailingListId' => $sendout->excludedMailingListIds,
                'subscriptionStatus' => 'subscribed',
            ]);
    }

    /**
     * Returns sent recipients query.
     */
    private function getSentRecipientsQuery(SendoutElement $sendout, bool $todayOnly = false): ActiveQuery
    {
        $query = ContactCampaignRecord::find()
            ->select(['contactId'])
            ->where(['sendoutId' => $sendout->id])
            ->andWhere(['not', ['sent' => null]]);

        if ($todayOnly) {
            $now = new DateTime();

            // Add condition that sent is today
            $query->andWhere(Db::parseDateParam('sent', $now->format('Y-m-d'), '>'));
        }

        return $query;
    }

    /**
     * Returns the standard sendout’s pending recipient contact IDs.
     *
     * @return int[]
     */
    private function getPendingRecipientsStandardIds(SendoutElement $sendout): array
    {
        App::maxPowerCaptain();

        // Get contacts subscribed to sendout’s mailing lists
        $query = ContactMailingListRecord::find()
            ->select(['contactId'])
            ->andWhere([
                'mailingListId' => $sendout->mailingListIds,
                'subscriptionStatus' => 'subscribed',
            ]);

        // A draft can have a subscription, but it only becomes a recipient when published.
        $query->innerJoin(Table::ELEMENTS . ' contactElement', '[[contactElement.id]] = [[contactId]]')
            ->andWhere(['contactElement.draftId' => null]);

        // Ensure contacts have not complained, bounced, or been blocked (in contact record)
        $query->innerJoin(ContactRecord::tableName() . ' contact', '[[contact.id]] = [[contactId]]')
            ->andWhere([
                'contact.complained' => null,
                'contact.bounced' => null,
                'contact.blocked' => null,
            ]);

        // Exclude contacts subscribed to sendout’s excluded mailing lists
        $query->andWhere(['not', ['contactId' => $this->getExcludedMailingListRecipientsQuery($sendout)]]);

        // Check whether we should exclude recipients that were sent to today only
        $schedule = $sendout->getSchedule();
        $excludeSentTodayOnly = $sendout->sendoutType == 'recurring' && $schedule->canSendToContactsMultipleTimes;

        // Exclude sent recipients
        $query->andWhere(['not', ['contactId' => $this->getSentRecipientsQuery($sendout, $excludeSentTodayOnly)]]);

        // Get contact IDs
        $contactIds = $query->column();

        return $this->filterContactIdsBySegments($sendout, $contactIds);
    }

    /**
     * Returns the standard sendout’s pending recipients.
     *
     * @return  array<int, array{
     *              contactId: int,
     *              mailingListId: int,
     *              subscribed: string,
     *          }>
     */
    private function getPendingRecipientsStandard(SendoutElement $sendout, int $limit = null): array
    {
        $contactIds = $this->getPendingRecipientsStandardIds($sendout);

        if ($limit !== null) {
            $contactIds = array_slice($contactIds, 0, $limit);
        }

        /** @var array $recipients */
        $recipients = ContactMailingListRecord::find()
            ->select(['contactId', 'mailingListId' => 'MIN([[mailingListId]])', 'subscribed' => 'MIN([[subscribed]])'])
            ->groupBy(['contactId'])
            ->andWhere([
                'contactId' => $contactIds,
                'mailingListId' => $sendout->mailingListIds,
                'subscriptionStatus' => 'subscribed',
            ])
            ->orderBy(['contactId' => SORT_ASC])
            ->asArray()
            ->all();

        return $recipients;
    }

    /**
     * Returns the automated sendout’s pending recipients.
     */
    private function getPendingRecipientsAutomated(SendoutElement $sendout, int $limit = null): array
    {
        // We can only apply the limit after we have the filtered the recipients.
        $recipients = $this->getPendingRecipientsStandard($sendout);

        /** @var AutomatedScheduleModel $schedule */
        $schedule = $sendout->getSchedule();
        $subscriptionCutoff = $sendout->sendDate ?? $sendout->dateCreated;

        // Remove any contacts that do not meet the conditions
        foreach ($recipients as $key => $recipient) {
            $subscribedDateTime = DateTimeHelper::toDateTime($recipient['subscribed']);
            $subscribedDateTimePlusDelay = (clone $subscribedDateTime)->modify('+' . $schedule->timeDelay . ' ' . $schedule->timeDelayInterval);

            // Compare the subscription date to the cutoff before applying the delay.
            if ($subscribedDateTime < $subscriptionCutoff || !DateTimeHelper::isInThePast($subscribedDateTimePlusDelay)) {
                unset($recipients[$key]);
            }
        }

        if ($limit !== null) {
            $recipients = array_slice($recipients, 0, $limit);
        }

        return $recipients;
    }

    /**
     * Returns the singular sendout’s pending contact IDs.
     */
    private function getPendingRecipientsSingular(SendoutElement $sendout, int $limit = null): array
    {
        $recipients = [];
        $excludeContactIds = $this->getSentRecipientsQuery($sendout)->column();
        $contactIds = array_diff($sendout->contactIds ?? [], $excludeContactIds);

        if ($contactIds === []) {
            return [];
        }

        $contactIds = ContactElement::find()
            ->id(array_values($contactIds))
            ->status(ContactElement::STATUS_ACTIVE)
            ->fixedOrder()
            ->ids();

        $contactIds = $this->filterContactIdsBySegments($sendout, $contactIds);

        if ($limit !== null) {
            $contactIds = array_slice($contactIds, 0, $limit);
        }

        foreach ($contactIds as $contactId) {
            $recipients[] = [
                'contactId' => $contactId,
                'mailingListId' => null,
                'subscribed' => null,
            ];
        }

        return $recipients;
    }

    /**
     * Filters contact IDs by the sendout's selected segments.
     *
     * @param int[] $contactIds
     * @return int[]
     * @since 3.9.0
     */
    private function filterContactIdsBySegments(SendoutElement $sendout, array $contactIds): array
    {
        if (!$sendout->segmentIds) {
            return $contactIds;
        }

        $segments = $sendout->getSegments();
        if (!$segments) {
            return $contactIds;
        }

        if ($sendout->segmentMatch === SendoutElement::SEGMENT_MATCH_ANY) {
            $matchingContactIds = [];
            foreach ($segments as $segment) {
                array_push($matchingContactIds, ...Campaign::$plugin->segments->getFilteredContactIds($segment, $contactIds));
            }

            return array_values(array_intersect($contactIds, array_unique($matchingContactIds)));
        }

        foreach ($segments as $segment) {
            $contactIds = Campaign::$plugin->segments->getFilteredContactIds($segment, $contactIds);
        }

        return $contactIds;
    }

    /**
     * Updates a sendout’s record with the provided fields.
     */
    private function updateSendoutRecord(SendoutElement $sendout, array $fields): bool
    {
        /** @var SendoutRecord|null $sendoutRecord */
        $sendoutRecord = SendoutRecord::find()->where(['id' => $sendout->id])->one();

        if ($sendoutRecord === null) {
            return false;
        }

        // Set attributes from sendout’s fields
        $sendoutRecord->setAttributes($sendout->toArray($fields), false);

        if (!$sendoutRecord->save()) {
            return false;
        }

        // Invalidate caches for the sendout, since the update may have been
        // made programmatically.
        Craft::$app->getElements()->invalidateCachesForElement($sendout);

        return true;
    }

    /**
     * Converts links.
     */
    private function convertLinks(string $body, ContactElement $contact, SendoutElement $sendout): string
    {
        if (Campaign::$plugin->settings->disableLinkTracking) {
            return $body;
        }

        // Get base URL
        $path = Craft::$app->getConfig()->getGeneral()->actionTrigger . '/campaign/t/click';
        $baseUrl = UrlHelper::siteUrl($path, ['cid' => $contact->cid, 'sid' => $sendout->sid]);

        // Use DOMDocument to parse links
        $dom = new DOMDocument();

        // Suppress markup errors and prepend XML tag to force utf-8 encoding (https://gist.github.com/Xeoncross/9401853)
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $body);

        $elements = $dom->getElementsByTagName('a');

        foreach ($elements as $element) {
            $url = $element->getAttribute('href');
            $title = $element->getAttribute('title');

            // If URL begins with http
            if (str_starts_with($url, 'http')) {
                // Ignore if unsubscribe link
                if (preg_match('/\/campaign\/(t|tracker)\/unsubscribe/i', $url)) {
                    continue;
                }

                $key = $url . ':' . $title;

                // If link has not yet been converted
                if (!isset($this->links[$key])) {
                    // Check for link record in database
                    $linkRecord = LinkRecord::findOne([
                        'campaignId' => $sendout->campaignId,
                        'url' => $url,
                        'title' => $title,
                    ]);

                    // Create new record if not found
                    if ($linkRecord === null) {
                        $linkRecord = new LinkRecord();
                        $linkRecord->campaignId = $sendout->campaignId;
                        $linkRecord->url = $url;
                        $linkRecord->title = $title;

                        $linkRecord->save();
                    }

                    // Add link to converted links
                    $this->links[$key] = $linkRecord->lid;
                }

                $lid = $this->links[$key];

                // Replace href attribute
                $element->setAttribute('href', $baseUrl . '&lid=' . $lid);
            }
        }

        // Save document element to maintain utf-8 encoding (https://gist.github.com/Xeoncross/9401853)
        return $dom->saveHTML($dom->documentElement);
    }

    /**
     * Sends a message, potentially with multiple attempts.
     */
    private function sendMessage(MessageInterface $message): bool
    {
        $mailer = Campaign::$plugin->mailer;
        for ($i = 0; $i < Campaign::$plugin->settings->maxSendAttempts; $i++) {
            if ($mailer->send($message)) {
                return true;
            }

            // Hang on a second, in case we’re being throttled.
            sleep(1);
        }

        return false;
    }
}
