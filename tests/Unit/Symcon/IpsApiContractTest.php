<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Symcon;

use IPSModuleStrict;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

final class IpsApiContractTest extends TestCase
{
    /**
     * Offizielle öffentliche und geschützte Methoden von IPSModuleStrict (IP-Symcon 8.2, symcon/SymconStubs).
     * Nicht existierende Methoden wie UnregisterTimer dürfen hier nicht eingetragen werden.
     *
     * @var list<string>
     */
    private const REAL_IPS_MODULE_STRICT_METHODS = [
        '__construct',
        'Create',
        'Destroy',
        'Migrate',
        'GetPersistence',
        'ApplyPersistence',
        'GetProperty',
        'SetProperty',
        'GetConfiguration',
        'SetConfiguration',
        'MessageSink',
        'HasChanges',
        'ResetChanges',
        'ApplyChanges',
        'GetReceiveDataFilter',
        'ReceiveData',
        'ForwardData',
        'GetForwardDataFilter',
        'RequestAction',
        'GetCompatibleParents',
        'GetConfigurationForm',
        'GetConfigurationForParent',
        'Translate',
        'GetReferenceList',
        'GetIDForIdent',
        'RegisterPropertyBoolean',
        'RegisterPropertyInteger',
        'RegisterPropertyFloat',
        'RegisterPropertyString',
        'RegisterAttributeBoolean',
        'RegisterAttributeInteger',
        'RegisterAttributeFloat',
        'RegisterAttributeString',
        'RegisterOnceTimer',
        'RegisterTimer',
        'SetTimerInterval',
        'GetTimerInterval',
        'RegisterScript',
        'RegisterVariableBoolean',
        'RegisterVariableInteger',
        'RegisterVariableFloat',
        'RegisterVariableString',
        'UnregisterVariable',
        'MaintainVariable',
        'EnableAction',
        'DisableAction',
        'MaintainAction',
        'ReadPropertyBoolean',
        'ReadPropertyInteger',
        'ReadPropertyFloat',
        'ReadPropertyString',
        'ReadAttributeBoolean',
        'ReadAttributeInteger',
        'ReadAttributeFloat',
        'ReadAttributeString',
        'WriteAttributeBoolean',
        'WriteAttributeInteger',
        'WriteAttributeFloat',
        'WriteAttributeString',
        'SendDataToParent',
        'SendDataToChildren',
        'SetStatus',
        'GetStatus',
        'SetSummary',
        'SetBuffer',
        'GetBufferList',
        'GetBuffer',
        'SendDebug',
        'GetMessageList',
        'RegisterMessage',
        'UnregisterMessage',
        'SetReceiveDataFilter',
        'SetForwardDataFilter',
        'RegisterReference',
        'UnregisterReference',
        'ReloadForm',
        'UpdateFormField',
        'SetVisualizationType',
        'UpdateVisualizationValue',
        'GetValue',
        'SetValue',
        'LogMessage',
        'HasActiveParent',
        'RegisterHook',
        'ProcessHookData',
        'UnregisterHook',
        'RegisterOAuth',
        'ProcessOAuthData',
        'UnregisterOAuth',
    ];

    /**
     * Erlaubte globale IP-Symcon-Kernelfunktionen in unseren Modulen.
     *
     * @var list<string>
     */
    private const REAL_IPS_KERNEL_FUNCTIONS = [
        'IPS_DeleteEvent',
        'IPS_EventExists',
        'IPS_GetInstance',
        'IPS_GetInstanceListByModuleID',
        'IPS_GetKernelRunlevel',
        'IPS_GetName',
        'IPS_GetObject',
        'IPS_GetObjectIDByIdent',
        'IPS_GetProperty',
        'IPS_GetSystemLanguage',
        'IPS_LogMessage',
        'IPS_HasChildren',
        'IPS_SemaphoreEnter',
        'IPS_SemaphoreLeave',
        'IPS_SetHidden',
        'IPS_SetName',
        'IPS_VariableExists',
    ];

    /**
     * IPS-Lifecycle-Methoden, die nicht als PREFIX_* exportiert werden.
     *
     * @var list<string>
     */
    private const IPS_LIFECYCLE_METHODS = [
        '__construct',
        'Create',
        'Destroy',
        'Migrate',
        'ApplyChanges',
        'MessageSink',
        'ReceiveData',
        'ForwardData',
        'RequestAction',
        'GetCompatibleParents',
        'GetConfigurationForm',
        'GetConfigurationForParent',
        'GetReferenceList',
        'Translate',
    ];

    private const ALLOWED_EXPORT_PARAM_TYPES = ['bool', 'int', 'float', 'string'];

    public function testStubClassOnlyExposesRealIpsModuleStrictMethods(): void
    {
        $reflection = new ReflectionClass(IPSModuleStrict::class);
        $this->assertFalse($reflection->hasMethod('UnregisterTimer'), 'IPSModuleStrict has no UnregisterTimer method in real IPS');

        foreach ($reflection->getMethods() as $method) {
            $this->assertContains(
                $method->getName(),
                self::REAL_IPS_MODULE_STRICT_METHODS,
                sprintf('Stub IPSModuleStrict defines non-existent IPS method "%s"', $method->getName()),
            );
        }
    }

    public function testModulesOnlyCallRealIpsModuleStrictAndKernelApis(): void
    {
        $modules = array_values(array_filter(
            ['JuControlCloudDiscovery', 'JuControlCloudGateway', 'JuControlDevice', 'JuControlConfigurator'],
            fn (string $dir): bool => is_file($this->repoRoot() . '/' . $dir . '/module.php'),
        ));

        $this->assertNotEmpty($modules);

        foreach ($modules as $module) {
            $src = (string) file_get_contents($this->repoRoot() . '/' . $module . '/module.php');
            if (!str_contains($src, 'extends IPSModuleStrict')) {
                continue;
            }

            preg_match_all('/function\s+([A-Za-z0-9_]+)\s*\(/', $src, $definedMatches);
            $defined = array_flip($definedMatches[1]);

            preg_match_all('/\$this->([A-Za-z0-9_]+)\s*\(/', $src, $callMatches);
            foreach (array_unique($callMatches[1]) as $method) {
                if (isset($defined[$method])) {
                    continue;
                }
                $this->assertContains(
                    $method,
                    self::REAL_IPS_MODULE_STRICT_METHODS,
                    sprintf('%s/module.php calls non-existent IPSModuleStrict method "$this->%s()"', $module, $method),
                );
            }

            preg_match_all('/\b(IPS_[A-Za-z0-9_]+)\s*\(/', $src, $globalMatches);
            foreach (array_unique($globalMatches[1]) as $fn) {
                $this->assertContains(
                    $fn,
                    self::REAL_IPS_KERNEL_FUNCTIONS,
                    sprintf('%s/module.php calls unverified IPS kernel function "%s()"', $module, $fn),
                );
            }
        }
    }

    public function testModulePublicMethodsComplyWithIpsExportRules(): void
    {
        $modules = array_values(array_filter(
            ['JuControlCloudDiscovery', 'JuControlCloudGateway', 'JuControlDevice', 'JuControlConfigurator'],
            fn (string $dir): bool => is_file($this->repoRoot() . '/' . $dir . '/module.php'),
        ));

        foreach ($modules as $module) {
            $path = $this->repoRoot() . '/' . $module . '/module.php';
            $src = (string) file_get_contents($path);
            if (!str_contains($src, 'extends IPSModuleStrict')) {
                continue;
            }

            require_once $path;
            $reflection = new ReflectionClass($module);

            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $module) {
                    continue;
                }
                if (in_array($method->getName(), self::IPS_LIFECYCLE_METHODS, true)) {
                    continue;
                }

                foreach ($method->getParameters() as $param) {
                    $type = $param->getType();
                    $this->assertInstanceOf(
                        ReflectionNamedType::class,
                        $type,
                        sprintf('%s::%s() parameter $%s must have a scalar type hint (bool|int|float|string)', $module, $method->getName(), $param->getName()),
                    );
                    $this->assertFalse(
                        $type->allowsNull(),
                        sprintf('%s::%s() parameter $%s must not be nullable for IPS export', $module, $method->getName(), $param->getName()),
                    );
                    $this->assertContains(
                        $type->getName(),
                        self::ALLOWED_EXPORT_PARAM_TYPES,
                        sprintf('%s::%s() parameter $%s has unsupported IPS export type "%s"', $module, $method->getName(), $param->getName(), $type->getName()),
                    );
                }
            }
        }
    }

    public function testModuleDataFlowGuidsAreMutuallyCompatibleForAllCompatibleParents(): void
    {
        $modulesById = $this->loadModulesById();
        $this->assertNotEmpty($modulesById);

        foreach ($modulesById as $moduleId => $meta) {
            $className = $meta['name'];
            $path = $this->repoRoot() . '/' . $className . '/module.php';
            if (!is_file($path)) {
                continue;
            }
            require_once $path;
            $reflection = new ReflectionClass($className);
            if (!$reflection->hasMethod('GetCompatibleParents') || $reflection->getMethod('GetCompatibleParents')->getDeclaringClass()->getName() !== $className) {
                continue;
            }

            /** @var IPSModuleStrict $instance */
            $instance = $reflection->newInstanceWithoutConstructor();
            $parents = json_decode($instance->GetCompatibleParents(), true, 512, JSON_THROW_ON_ERROR);
            $parentIds = is_array($parents['moduleIDs'] ?? null) ? $parents['moduleIDs'] : [];
            $this->assertNotEmpty($parentIds, sprintf('%s::GetCompatibleParents() returned no moduleIDs', $className));

            foreach ($parentIds as $parentId) {
                $this->assertArrayHasKey(
                    $parentId,
                    $modulesById,
                    sprintf('%s references unknown parent moduleID %s', $className, $parentId),
                );
                $parentMeta = $modulesById[$parentId];

                foreach ($meta['parentRequirements'] as $req) {
                    $this->assertContains(
                        $req,
                        $parentMeta['implemented'],
                        sprintf('DataFlow mismatch: child %s (%s) requires parent GUID %s not in %s.implemented', $className, $moduleId, $req, $parentMeta['name']),
                    );
                }

                foreach ($parentMeta['childRequirements'] as $req) {
                    $this->assertContains(
                        $req,
                        $meta['implemented'],
                        sprintf('DataFlow mismatch: parent %s (%s) requires child GUID %s not in %s.implemented', $parentMeta['name'], $parentId, $req, $className),
                    );
                }
            }
        }
    }

    /**
     * @return array<string, array{name: string, parentRequirements: list<string>, childRequirements: list<string>, implemented: list<string>}>
     */
    private function loadModulesById(): array
    {
        $modules = [];
        foreach (['JuControlCloudDiscovery', 'JuControlCloudGateway', 'JuControlDevice', 'JuControlConfigurator'] as $dir) {
            $jsonPath = $this->repoRoot() . '/' . $dir . '/module.json';
            if (!is_file($jsonPath)) {
                continue;
            }
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode((string) file_get_contents($jsonPath), true, 512, JSON_THROW_ON_ERROR);
            $modules[(string) $decoded['id']] = [
                'name' => (string) $decoded['name'],
                'parentRequirements' => array_values((array) ($decoded['parentRequirements'] ?? [])),
                'childRequirements' => array_values((array) ($decoded['childRequirements'] ?? [])),
                'implemented' => array_values((array) ($decoded['implemented'] ?? [])),
            ];
        }

        return $modules;
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
