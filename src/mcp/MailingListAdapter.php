<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\campaign\mcp;

use craft\base\ElementInterface;
use craft\mcp\ElementQueryCriteria;
use Mcp\Exception\ToolCallException;
use putyourlightson\campaign\Campaign;
use putyourlightson\campaign\elements\MailingListElement;

class MailingListAdapter extends BaseCampaignElementAdapter
{
    public static function handle(): string
    {
        return 'mailingLists';
    }

    public static function elementType(): string
    {
        return MailingListElement::class;
    }

    protected function creationContext(): array
    {
        return ['mailingListTypeId' => self::ID];
    }

    protected function requiredContext(): array
    {
        return ['mailingListTypeId'];
    }

    protected function criteriaProperties(): array
    {
        return [
            'mailingListType' => ElementQueryCriteria::StringOrStringsSchema,
            'mailingListTypeId' => ElementQueryCriteria::IntegerOrIntegersSchema,
        ];
    }

    /** @param MailingListElement $element */
    protected function configureElement(ElementInterface $element, array $attributes): void
    {
        if (isset($attributes['mailingListTypeId'])) {
            $type = Campaign::$plugin->mailingListTypes->getMailingListTypeById($attributes['mailingListTypeId'])
                ?? throw new ToolCallException('Mailing list type not found.');
            $element->siteId = $type->siteId;
        }

        parent::configureElement($element, $attributes);
    }
}
