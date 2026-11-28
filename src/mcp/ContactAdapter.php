<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\campaign\mcp;

use putyourlightson\campaign\elements\ContactElement;

class ContactAdapter extends BaseCampaignElementAdapter
{
    public static function handle(): string
    {
        return 'contacts';
    }

    public static function elementType(): string
    {
        return ContactElement::class;
    }

    protected function editableAttributes(): array
    {
        return [
            'email' => self::TEXT,
            'enabled' => ['type' => 'boolean'],
        ];
    }

    protected function requiredOnCreate(): array
    {
        return ['email'];
    }

    protected function criteriaProperties(): array
    {
        return ['email' => self::TEXT, 'mailingListId' => self::ID, 'segmentId' => self::ID];
    }
}
