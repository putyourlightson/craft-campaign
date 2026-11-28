<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\campaign\mcp;

use Craft;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use craft\mcp\elements\BaseElementAdapter;
use Mcp\Exception\ToolCallException;

abstract class BaseCampaignElementAdapter extends BaseElementAdapter
{
    protected const ID = ['type' => 'integer', 'minimum' => 1];
    protected const TEXT = ['type' => 'string'];
    protected const NULLABLE_TEXT = ['type' => ['string', 'null']];

    public function schema(): array
    {
        $schema = parent::schema();
        $schema['criteria']['additionalProperties'] = false;

        return $schema;
    }

    public function canDelete(User $actor, ElementInterface $element): bool
    {
        return $this->canView($actor, $element) && parent::canDelete($actor, $element);
    }

    public function fieldSchemaElement(?ElementInterface $element, array $context, User $actor): ElementInterface
    {
        if ($element === null) {
            foreach ($this->requiredContext() as $attribute) {
                if (!isset($context[$attribute])) {
                    throw new ToolCallException("Provide an element ID or UID, or provide context.$attribute for a new element.");
                }
            }
        }

        return parent::fieldSchemaElement($element, $context, $actor);
    }

    protected function findQuery(): ElementQueryInterface
    {
        return static::elementType()::find()->drafts(null)->status(null);
    }

    protected function createAttributesSchema(): array
    {
        return $this->objectSchema([
            ...$this->editableAttributes(),
            ...$this->creationContext(),
        ], [...$this->requiredContext(), ...$this->requiredOnCreate()]);
    }

    protected function updateAttributesSchema(): array
    {
        return $this->objectSchema($this->editableAttributes());
    }

    protected function fieldSchemaContextSchema(): ?array
    {
        $properties = $this->creationContext();

        return $properties === [] ? null : $this->objectSchema($properties);
    }

    protected function populate(ElementInterface $element, array $attributes, array $fields, User $actor): void
    {
        $this->configureElement($element, $attributes);
        $this->authorizeSave($actor, $element);
        $this->setFieldValues($element, $fields);
    }

    protected function newElement(array $context, User $actor): ElementInterface
    {
        $element = parent::newElement([], $actor);
        $this->configureElement($element, $context);

        return $element;
    }

    protected function configureElement(ElementInterface $element, array $attributes): void
    {
        Craft::configure($element, $attributes);
        $sites = Craft::$app->getSites();
        $element->siteId ??= ($element::isLocalized() ? $sites->getCurrentSite() : $sites->getPrimarySite())->id;
    }

    protected function authorizeSave(User $actor, ElementInterface $element): void
    {
        parent::authorizeSave($actor, $element);

        if ($element->id !== null && !$this->canView($actor, $element)) {
            throw new ToolCallException(sprintf('You are not authorized to view this %s.', $element::lowerDisplayName()));
        }
    }

    protected function editableAttributes(): array
    {
        return [
            'title' => self::TEXT,
            'slug' => self::NULLABLE_TEXT,
            'enabled' => ['type' => 'boolean'],
        ];
    }

    protected function creationContext(): array
    {
        return static::elementType()::isLocalized() ? ['siteId' => self::ID] : [];
    }

    protected function requiredContext(): array
    {
        return [];
    }

    protected function requiredOnCreate(): array
    {
        return ['title'];
    }

    protected function objectSchema(array $properties, array $required = []): array
    {
        $schema = ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false];

        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }
}
