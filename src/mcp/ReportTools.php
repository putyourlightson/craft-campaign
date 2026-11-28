<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\campaign\mcp;

use craft\mcp\attributes\RequiresPermission;
use craft\mcp\McpActor;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use putyourlightson\campaign\Campaign;
use putyourlightson\campaign\elements\CampaignElement;
use putyourlightson\campaign\elements\SendoutElement;
use putyourlightson\campaign\models\ContactActivityModel;
use putyourlightson\campaign\models\ContactCampaignModel;
use putyourlightson\campaign\models\LinkModel;

/**
 * Read-only MCP tools for Campaign’s campaign reports.
 */
class ReportTools
{
    private const MAX_LIMIT = 100;

    public function __construct(private readonly McpActor $actor)
    {
    }

    #[McpTool(
        name: 'campaign.reports.list',
        description: 'Lists sent campaign reports with engagement totals and rates, newest send first. Use this to compare campaigns across time.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('campaign:reports')]
    public function list(
        #[Schema(minimum: 1)]
        ?int $siteId = null,
        #[Schema(minimum: 1, maximum: self::MAX_LIMIT)]
        int $limit = 25,
        #[Schema(minimum: 0)]
        int $offset = 0,
    ): array {
        $this->requireReportPermission();
        $this->validatePage($limit, $offset);

        /** @var CampaignElement[] $campaigns */
        $campaigns = CampaignElement::find()
            ->siteId($siteId ?? '*')
            ->unique()
            ->status(CampaignElement::STATUS_SENT)
            ->orderBy(['lastSent' => SORT_DESC, 'elements.id' => SORT_DESC])
            ->limit($limit + 1)
            ->offset($offset)
            ->all();

        return $this->page('campaigns', array_map($this->summary(...), $campaigns), $limit, $offset);
    }

    #[McpTool(
        name: 'campaign.reports.get',
        description: 'Reads a campaign report with engagement totals, rates, first send date, sendout count, and the top 100 countries and device groups. Rates are percentages. Click rate is clicked divided by opened, and click-through rate is clicked divided by recipients.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('campaign:reports')]
    public function get(#[Schema(minimum: 1)] int $campaignId): array
    {
        $campaign = $this->requireCampaign($campaignId);
        $reports = Campaign::$plugin->reports;

        return [
            ...$this->summary($campaign),
            'dateFirstSent' => $reports->getCampaignFirstSentDate($campaignId)?->format(DATE_ATOM),
            'sendouts' => (int)SendoutElement::find()->siteId($campaign->siteId)->campaignId($campaignId)->count(),
            'locations' => array_map(static fn(array $location): array => [
                'country' => $location['country'],
                'countryCode' => $location['countryCode'],
                'count' => (int)$location['count'],
                'countRate' => $location['countRate'],
            ], $reports->getCampaignLocations($campaignId, self::MAX_LIMIT)),
            'devices' => array_map(static fn(array $device): array => [
                'device' => $device['device'],
                'os' => $device['os'],
                'client' => $device['client'],
                'count' => (int)$device['count'],
                'countRate' => $device['countRate'],
            ], $reports->getCampaignDevices($campaignId, detailed: true, limit: self::MAX_LIMIT)),
        ];
    }

    #[McpTool(
        name: 'campaign.reports.links',
        description: 'Lists tracked links for a campaign, ranked by unique then total clicks. Each row includes the destination URL, link title, clicked (unique clicks), and clicks (total clicks).',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('campaign:reports')]
    public function links(
        #[Schema(minimum: 1)]
        int $campaignId,
        #[Schema(minimum: 1, maximum: self::MAX_LIMIT)]
        int $limit = 25,
        #[Schema(minimum: 0)]
        int $offset = 0,
    ): array {
        $this->requireCampaign($campaignId);
        $this->validatePage($limit, $offset);
        $links = Campaign::$plugin->reports->getCampaignLinks($campaignId, $limit + 1, $offset);

        return [
            'campaignId' => $campaignId,
            ...$this->page('links', array_map(static fn(LinkModel $link): array => [
                'url' => $link->url,
                'title' => $link->title,
                'clicked' => $link->clicked,
                'clicks' => $link->clicks,
            ], $links), $limit, $offset),
        ];
    }

    #[McpTool(
        name: 'campaign.reports.chart',
        description: 'Reads the campaign report chart as interaction counts by Unix timestamp in seconds.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('campaign:reports')]
    public function chart(
        #[Schema(minimum: 1)]
        int $campaignId,
        #[Schema(enum: ['minutes', 'hours', 'days', 'months', 'years'])]
        string $interval = 'hours',
    ): array {
        $this->requireCampaign($campaignId);
        $this->requireActivityTracking();
        $data = Campaign::$plugin->reports->getCampaignChartData($campaignId, $interval);
        $series = [];

        foreach ($data['interactions'] ?? [] as $interaction) {
            $counts = $data['activity'][$interaction] ?? [];
            ksort($counts);
            $series[$interaction] = array_map(
                static fn(int $timestamp, int $count): array => ['timestamp' => $timestamp, 'count' => $count],
                array_keys($counts),
                array_values($counts),
            );
        }

        return ['campaignId' => $campaignId, 'interval' => $interval, 'series' => $series];
    }

    #[McpTool(
        name: 'campaign.reports.recipients',
        description: 'Lists campaign recipients and their send dates. Optionally filter by sendout ID.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('campaign:reports')]
    public function recipients(
        #[Schema(minimum: 1)]
        int $campaignId,
        #[Schema(minimum: 1)]
        ?int $sendoutId = null,
        #[Schema(minimum: 1, maximum: self::MAX_LIMIT)]
        int $limit = 25,
        #[Schema(minimum: 0)]
        int $offset = 0,
    ): array {
        $this->requireCampaign($campaignId);
        $this->validatePage($limit, $offset);
        $recipients = Campaign::$plugin->reports->getCampaignRecipients($campaignId, $sendoutId, $limit + 1, $offset);

        return [
            'campaignId' => $campaignId,
            ...$this->page('recipients', array_map(static fn(ContactCampaignModel $recipient): array => [
                'contactId' => $recipient->contactId,
                'email' => $recipient->contactEmail,
                'sendoutId' => $recipient->sendoutId,
                'sendoutTitle' => $recipient->sendoutTitle,
                'sent' => $recipient->sent?->format(DATE_ATOM),
            ], $recipients), $limit, $offset),
        ];
    }

    #[McpTool(
        name: 'campaign.reports.activity',
        description: 'Lists tracked contact activity for a campaign. Optionally filter by interaction.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('campaign:reports')]
    public function activity(
        #[Schema(minimum: 1)]
        int $campaignId,
        #[Schema(enum: ContactCampaignModel::INTERACTIONS)]
        ?string $interaction = null,
        #[Schema(minimum: 1, maximum: self::MAX_LIMIT)]
        int $limit = 25,
        #[Schema(minimum: 0)]
        int $offset = 0,
    ): array {
        $this->requireCampaign($campaignId);
        $this->requireActivityTracking();
        $this->validatePage($limit, $offset);
        if ($interaction !== null && !in_array($interaction, ContactCampaignModel::INTERACTIONS, true)) {
            throw new ToolCallException('Unsupported campaign interaction.');
        }

        $activity = Campaign::$plugin->reports->getCampaignContactActivity($campaignId, $interaction, $limit + 1, $offset);

        return [
            'campaignId' => $campaignId,
            ...$this->page('activity', array_map(static fn(ContactActivityModel $item): array => [
                'contactId' => $item->model->contactId,
                'email' => $item->model instanceof ContactCampaignModel ? $item->model->contactEmail : null,
                'interaction' => $item->interaction,
                'date' => $item->date->format(DATE_ATOM),
                'count' => $item->count,
                'links' => $item->links,
            ], $activity), $limit, $offset),
        ];
    }

    private function requireReportPermission(): void
    {
        if (!$this->actor->user()->can('campaign:reports')) {
            throw new ToolCallException('You are not authorized to view Campaign reports.');
        }
    }

    private function requireCampaign(int $campaignId): CampaignElement
    {
        $this->requireReportPermission();

        return Campaign::$plugin->campaigns->getCampaignById($campaignId)
            ?? throw new ToolCallException('Campaign not found.');
    }

    private function requireActivityTracking(): void
    {
        if (Campaign::$plugin->settings->enableAnonymousTracking) {
            throw new ToolCallException('Chart and contact activity data are unavailable when anonymous tracking is enabled.');
        }
    }

    private function summary(CampaignElement $campaign): array
    {
        return [
            'campaignId' => $campaign->id,
            'siteId' => $campaign->siteId,
            'title' => $campaign->title,
            'lastSent' => $campaign->lastSent?->format(DATE_ATOM),
            'recipients' => $campaign->recipients,
            'opened' => $campaign->opened,
            'clicked' => $campaign->clicked,
            'opens' => $campaign->opens,
            'clicks' => $campaign->clicks,
            'bounced' => $campaign->bounced,
            'unsubscribed' => $campaign->unsubscribed,
            'complained' => $campaign->complained,
            'openRate' => $campaign->getOpenRate(),
            'clickRate' => $campaign->getClickRate(),
            'clickThroughRate' => $campaign->getRate('clicked'),
        ];
    }

    private function validatePage(int $limit, int $offset): void
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT || $offset < 0) {
            throw new ToolCallException('Provide a limit between 1 and 100 and a non-negative offset.');
        }
    }

    private function page(string $key, array $rows, int $limit, int $offset): array
    {
        return [
            $key => array_values(array_slice($rows, 0, $limit)),
            'nextOffset' => count($rows) > $limit ? $offset + $limit : null,
        ];
    }
}
