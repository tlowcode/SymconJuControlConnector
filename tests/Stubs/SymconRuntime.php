<?php

declare(strict_types=1);

namespace JuControl\Tests\Stubs;

final class SymconRuntime
{
    public static int $kernelRunlevel = 10103; // KR_READY
    public static int $nextObjectId = 10000;

    /** @var array<int, object> */
    public static array $instances = [];

    /** @var array<int, string> */
    public static array $instanceModuleIds = [];

    /** @var array<int, int> */
    public static array $instanceParents = [];

    /** @var array<int, int> */
    public static array $instanceStatus = [];

    /** @var array<int, array<string, mixed>> */
    public static array $properties = [];

    /** @var array<int, array<string, mixed>> */
    public static array $attributes = [];

    /** @var array<int, array<string, string>> */
    public static array $buffers = [];

    /** @var array<int, array<string, array{interval: int, script: string}>> */
    public static array $timers = [];

    /** @var array<int, array<string, array{id: int, name: string, type: int, presentation: mixed, position: int, value: mixed, action: bool}>> */
    public static array $variables = [];

    /** @var array<int, string> */
    public static array $receiveDataFilters = [];

    /** @var array<int, list<string>> */
    public static array $sentToChildren = [];

    /** @var array<int, list<array{field: string, parameter: string, value: mixed}>> */
    public static array $formFieldUpdates = [];

    /** @var array<string, int> */
    public static array $activeSemaphores = [];

    /** @var list<array{action: string, key: string}> */
    public static array $semaphoreLog = [];

    /** @var array<int, array<string, int>> */
    public static array $orphanedEvents = [];

    /** @var array<int, list<int>> */
    public static array $objectChildren = [];

    /** @var array<int, bool> */
    public static array $hiddenObjects = [];

    public static string $systemLanguage = 'en_US';

    /** @var list<array{sender: string, message: string}> */
    public static array $logMessages = [];

    /** @var list<array{id: int, message: string, type: int}> Einträge aus $this->LogMessage() */
    public static array $moduleLog = [];

    /** @var list<array{id: int, message: string, data: string}> Einträge aus $this->SendDebug() */
    public static array $debugLog = [];

    /** @var array<int, string> */
    public static array $instanceNames = [];

    public static function reset(int $kernelRunlevel = 10103): void
    {
        self::$systemLanguage = 'en_US';
        self::$logMessages = [];
        self::$moduleLog = [];
        self::$debugLog = [];
        self::$instanceNames = [];
        self::$kernelRunlevel = $kernelRunlevel;
        self::$nextObjectId = 10000;
        self::$instances = [];
        self::$instanceModuleIds = [];
        self::$instanceParents = [];
        self::$instanceStatus = [];
        self::$properties = [];
        self::$attributes = [];
        self::$buffers = [];
        self::$timers = [];
        self::$variables = [];
        self::$receiveDataFilters = [];
        self::$sentToChildren = [];
        self::$formFieldUpdates = [];
        self::$activeSemaphores = [];
        self::$semaphoreLog = [];
        self::$orphanedEvents = [];
        self::$objectChildren = [];
        self::$hiddenObjects = [];
    }

    public static function registerInstance(int $id, object $instance, string $moduleId, int $parentId = 0): void
    {
        self::$instances[$id] = $instance;
        self::$instanceModuleIds[$id] = $moduleId;
        self::$instanceParents[$id] = $parentId;
        self::$instanceStatus[$id] = 102;
        self::$properties[$id] ??= [];
        self::$attributes[$id] ??= [];
        self::$buffers[$id] ??= [];
        self::$timers[$id] ??= [];
        self::$variables[$id] ??= [];
        self::$sentToChildren[$id] = [];
        self::$formFieldUpdates[$id] = [];
    }

    public static function setParent(int $childId, int $parentId): void
    {
        self::$instanceParents[$childId] = $parentId;
    }

    public static function setProperty(int $instanceId, string $name, mixed $value): void
    {
        self::$properties[$instanceId][$name] = $value;
    }

    public static function routeDataToChildren(int $parentId, string $jsonData): void
    {
        self::$sentToChildren[$parentId][] = $jsonData;

        foreach (self::$instanceParents as $childId => $assignedParentId) {
            if ($assignedParentId !== $parentId) {
                continue;
            }
            $child = self::$instances[$childId] ?? null;
            if ($child === null || !method_exists($child, 'ReceiveData')) {
                continue;
            }

            $filter = self::$receiveDataFilters[$childId] ?? '';
            if ($filter !== '' && preg_match('/' . $filter . '/s', $jsonData) !== 1) {
                continue;
            }

            $child->ReceiveData($jsonData);
        }
    }

    public static function routeDataToParent(int $childId, string $jsonData): string
    {
        $parentId = self::$instanceParents[$childId] ?? 0;
        if ($parentId <= 0) {
            return '';
        }

        $parent = self::$instances[$parentId] ?? null;
        if ($parent === null || !method_exists($parent, 'ForwardData')) {
            return '';
        }

        return (string) $parent->ForwardData($jsonData);
    }
}
