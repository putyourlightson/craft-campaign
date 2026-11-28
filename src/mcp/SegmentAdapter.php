<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\campaign\mcp;

use putyourlightson\campaign\elements\SegmentElement;

class SegmentAdapter extends BaseCampaignElementAdapter
{
    public static function handle(): string
    {
        return 'segments';
    }

    public static function elementType(): string
    {
        return SegmentElement::class;
    }
}
