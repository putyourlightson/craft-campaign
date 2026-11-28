<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\campaign\mcp;

use craft\base\ElementInterface;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use Mcp\Exception\ToolCallException;
use putyourlightson\campaign\elements\SendoutElement;

class SendoutAdapter extends BaseCampaignElementAdapter
{
    public static function handle(): string
    {
        return 'sendouts';
    }

    public static function elementType(): string
    {
        return SendoutElement::class;
    }

    /** @param SendoutElement $element */
    public function canDelete(User $actor, ElementInterface $element): bool
    {
        return parent::canDelete($actor, $element) && $element->getIsDeletable();
    }

    protected function editableAttributes(): array
    {
        $ids = ['type' => ['array', 'null'], 'items' => self::ID];

        return [
            ...parent::editableAttributes(),
            'campaignId' => self::ID,
            'fromName' => self::TEXT,
            'fromEmail' => self::TEXT,
            'replyToEmail' => self::NULLABLE_TEXT,
            'subject' => self::TEXT,
            'mailingListIds' => $ids,
            'excludedMailingListIds' => $ids,
            'segmentIds' => $ids,
            'contactIds' => $ids,
            'notificationContactIds' => $ids,
            'segmentMatch' => ['enum' => [SendoutElement::SEGMENT_MATCH_ALL, SendoutElement::SEGMENT_MATCH_ANY]],
            'sendDate' => self::NULLABLE_TEXT,
            'schedule' => $this->objectSchema([
                'timeDelay' => ['type' => 'integer'],
                'timeDelayInterval' => self::TEXT,
                'frequency' => self::ID,
                'frequencyInterval' => self::TEXT,
                'monthlyScheduleType' => self::TEXT,
                'daysOfWeek' => ['type' => 'array', 'items' => self::ID, 'description' => 'Selected weekdays, numbered 1 through 7.'],
                'daysOfMonth' => ['type' => 'array', 'items' => self::ID, 'description' => 'Selected days of the month, numbered 1 through 31.'],
                'daysOfWeekInMonth' => ['type' => 'array', 'items' => self::ID, 'description' => 'Selected weekdays in a monthly schedule, numbered 1 through 7.'],
                'weeksOfMonth' => ['type' => 'array', 'items' => self::TEXT],
            ]),
        ];
    }

    protected function creationContext(): array
    {
        return [
            ...parent::creationContext(),
            'sendoutType' => ['enum' => array_keys(SendoutElement::sendoutTypes())],
        ];
    }

    protected function requiredContext(): array
    {
        return ['sendoutType'];
    }

    protected function requiredOnCreate(): array
    {
        return ['campaignId', 'fromName', 'fromEmail', 'subject'];
    }

    protected function criteriaProperties(): array
    {
        return [
            'campaignId' => self::ID,
            'mailingListId' => self::ID,
            'segmentId' => self::ID,
            'sendoutType' => self::TEXT,
        ];
    }

    /** @param SendoutElement $element */
    protected function configureElement(ElementInterface $element, array $attributes): void
    {
        if (isset($attributes['sendDate'])) {
            $attributes['sendDate'] = DateTimeHelper::toDateTime($attributes['sendDate'])
                ?: throw new ToolCallException('Invalid sendDate value.');
        }

        // The schedule setter selects a model based on the sendout type.
        $schedule = $attributes['schedule'] ?? null;
        unset($attributes['schedule']);
        parent::configureElement($element, $attributes);

        if ($schedule !== null) {
            foreach (['daysOfWeek', 'daysOfMonth', 'daysOfWeekInMonth'] as $attribute) {
                if (isset($schedule[$attribute])) {
                    $schedule[$attribute] = array_fill_keys($schedule[$attribute], true);
                }
            }

            $element->setSchedule($schedule);
        }
    }

    /** @param SendoutElement $element */
    protected function authorizeSave(User $actor, ElementInterface $element): void
    {
        parent::authorizeSave($actor, $element);

        if (!$element->getIsModifiable()) {
            throw new ToolCallException('Only unsent or paused sendouts can be edited.');
        }
    }
}
