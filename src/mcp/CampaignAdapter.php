<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\campaign\mcp;

use craft\base\ElementInterface;
use craft\mcp\ElementQueryCriteria;
use Mcp\Exception\ToolCallException;
use putyourlightson\campaign\Campaign;
use putyourlightson\campaign\elements\CampaignElement;

class CampaignAdapter extends BaseCampaignElementAdapter
{
    public static function handle(): string
    {
        return 'campaigns';
    }

    public static function elementType(): string
    {
        return CampaignElement::class;
    }

    protected function creationContext(): array
    {
        return ['campaignTypeId' => self::ID];
    }

    protected function requiredContext(): array
    {
        return ['campaignTypeId'];
    }

    protected function criteriaProperties(): array
    {
        return [
            'campaignType' => ElementQueryCriteria::StringOrStringsSchema,
            'campaignTypeId' => ElementQueryCriteria::IntegerOrIntegersSchema,
        ];
    }

    /** @param CampaignElement $element */
    protected function configureElement(ElementInterface $element, array $attributes): void
    {
        if (isset($attributes['campaignTypeId'])) {
            $type = Campaign::$plugin->campaignTypes->getCampaignTypeById($attributes['campaignTypeId'])
                ?? throw new ToolCallException('Campaign type not found.');
            $element->siteId = $type->siteId;
            if ($element->id === null) {
                $attributes['enabled'] ??= $type->enabledByDefault;
            }
        }

        parent::configureElement($element, $attributes);
    }
}
