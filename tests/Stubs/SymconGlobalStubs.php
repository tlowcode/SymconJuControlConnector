<?php

declare(strict_types=1);

use JuControl\Tests\Stubs\SymconRuntime;

if (!defined('KR_INIT')) {
    define('KR_INIT', 10101);
}
if (!defined('KR_READY')) {
    define('KR_READY', 10103);
}
if (!defined('IPS_KERNELMESSAGE')) {
    define('IPS_KERNELMESSAGE', 10100);
}
if (!defined('IM_CHANGESTATUS')) {
    define('IM_CHANGESTATUS', 10505);
}
if (!defined('IM_CONNECT')) {
    define('IM_CONNECT', 10507);
}
if (!defined('IM_DISCONNECT')) {
    define('IM_DISCONNECT', 10508);
}
if (!defined('KL_NOTIFY')) {
    define('KL_NOTIFY', 10203);
}
if (!defined('KL_WARNING')) {
    define('KL_WARNING', 10204);
}
if (!defined('KL_ERROR')) {
    define('KL_ERROR', 10205);
}
if (!defined('IS_ACTIVE')) {
    define('IS_ACTIVE', 102);
}
if (!defined('IS_INACTIVE')) {
    define('IS_INACTIVE', 104);
}
if (!defined('VARIABLETYPE_BOOLEAN')) {
    define('VARIABLETYPE_BOOLEAN', 0);
}
if (!defined('VARIABLETYPE_INTEGER')) {
    define('VARIABLETYPE_INTEGER', 1);
}
if (!defined('VARIABLETYPE_FLOAT')) {
    define('VARIABLETYPE_FLOAT', 2);
}
if (!defined('VARIABLETYPE_STRING')) {
    define('VARIABLETYPE_STRING', 3);
}
if (!defined('VARIABLE_PRESENTATION_VALUE_PRESENTATION')) {
    define('VARIABLE_PRESENTATION_VALUE_PRESENTATION', '{3319437D-7CDE-699D-750A-3C6A3841FA75}');
}
if (!defined('VARIABLE_PRESENTATION_SLIDER')) {
    define('VARIABLE_PRESENTATION_SLIDER', '{6B9CAFEF-59BB-7FAE-6725-3C8A4B3D6014}');
}
if (!defined('VARIABLE_PRESENTATION_ENUMERATION')) {
    define('VARIABLE_PRESENTATION_ENUMERATION', '{52D9E126-D7D2-2CBB-5E62-4CF7BA7C5D82}');
}
if (!defined('VARIABLE_PRESENTATION_SWITCH')) {
    define('VARIABLE_PRESENTATION_SWITCH', '{60AE6B26-B3E2-BDB1-A3A1-BE232940664B}');
}
if (!defined('VARIABLE_PRESENTATION_DATE_TIME')) {
    define('VARIABLE_PRESENTATION_DATE_TIME', '{497C4845-27FA-6E4F-AE37-5D951D3BDBF9}');
}

if (!function_exists('IPS_GetKernelRunlevel')) {
    function IPS_GetKernelRunlevel(): int
    {
        return SymconRuntime::$kernelRunlevel;
    }
}

if (!function_exists('IPS_SemaphoreEnter')) {
    function IPS_SemaphoreEnter(string $Name, int $Milliseconds): bool
    {
        SymconRuntime::$semaphoreLog[] = ['action' => 'enter', 'key' => $Name];
        SymconRuntime::$activeSemaphores[$Name] = (SymconRuntime::$activeSemaphores[$Name] ?? 0) + 1;

        return true;
    }
}

if (!function_exists('IPS_SemaphoreLeave')) {
    function IPS_SemaphoreLeave(string $Name): void
    {
        SymconRuntime::$semaphoreLog[] = ['action' => 'leave', 'key' => $Name];
        if (isset(SymconRuntime::$activeSemaphores[$Name])) {
            SymconRuntime::$activeSemaphores[$Name]--;
            if (SymconRuntime::$activeSemaphores[$Name] <= 0) {
                unset(SymconRuntime::$activeSemaphores[$Name]);
            }
        }
    }
}

if (!function_exists('IPS_GetInstance')) {
    /**
     * @return array<string, mixed>
     */
    function IPS_GetInstance(int $InstanceID): array
    {
        return [
            'InstanceID' => $InstanceID,
            'ConnectionID' => SymconRuntime::$instanceParents[$InstanceID] ?? 0,
            'InstanceStatus' => SymconRuntime::$instanceStatus[$InstanceID] ?? IS_INACTIVE,
            'ModuleInfo' => [
                'ModuleID' => SymconRuntime::$instanceModuleIds[$InstanceID] ?? '',
            ],
        ];
    }
}

if (!function_exists('IPS_GetInstanceListByModuleID')) {
    /**
     * @return list<int>
     */
    function IPS_GetInstanceListByModuleID(string $ModuleID): array
    {
        $result = [];
        foreach (SymconRuntime::$instanceModuleIds as $id => $modId) {
            if ($modId === $ModuleID) {
                $result[] = $id;
            }
        }

        return $result;
    }
}

if (!function_exists('IPS_GetProperty')) {
    function IPS_GetProperty(int $InstanceID, string $Name): mixed
    {
        return SymconRuntime::$properties[$InstanceID][$Name] ?? '';
    }
}

if (!function_exists('IPS_GetObjectIDByIdent')) {
    function IPS_GetObjectIDByIdent(string $Ident, int $ParentID): int|false
    {
        if (isset(SymconRuntime::$variables[$ParentID][$Ident])) {
            return SymconRuntime::$variables[$ParentID][$Ident]['id'];
        }
        if (isset(SymconRuntime::$orphanedEvents[$ParentID][$Ident])) {
            return SymconRuntime::$orphanedEvents[$ParentID][$Ident];
        }

        return false;
    }
}

if (!function_exists('IPS_DeleteEvent')) {
    function IPS_DeleteEvent(int $EventID): bool
    {
        foreach (SymconRuntime::$orphanedEvents as $parentId => $events) {
            foreach ($events as $ident => $id) {
                if ($id === $EventID) {
                    unset(SymconRuntime::$orphanedEvents[$parentId][$ident]);

                    return true;
                }
            }
        }

        return false;
    }
}

if (!function_exists('IPS_EventExists')) {
    function IPS_EventExists(int $EventID): bool
    {
        foreach (SymconRuntime::$orphanedEvents as $events) {
            if (in_array($EventID, $events, true)) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('GetValue')) {
    function GetValue(int $VariableID): mixed
    {
        foreach (SymconRuntime::$variables as $vars) {
            foreach ($vars as $var) {
                if ($var['id'] === $VariableID) {
                    return $var['value'];
                }
            }
        }

        return null;
    }
}

if (!function_exists('IPS_VariableExists')) {
    function IPS_VariableExists(int $VariableID): bool
    {
        foreach (SymconRuntime::$variables as $vars) {
            foreach ($vars as $var) {
                if ($var['id'] === $VariableID) {
                    return true;
                }
            }
        }

        return false;
    }
}

if (!function_exists('IPS_HasChildren')) {
    function IPS_HasChildren(int $ObjectID): bool
    {
        return (SymconRuntime::$objectChildren[$ObjectID] ?? []) !== [];
    }
}

if (!function_exists('IPS_GetSystemLanguage')) {
    function IPS_GetSystemLanguage(): string
    {
        return SymconRuntime::$systemLanguage;
    }
}

if (!function_exists('IPS_LogMessage')) {
    function IPS_LogMessage(string $Sender, string $Message): bool
    {
        SymconRuntime::$logMessages[] = ['sender' => $Sender, 'message' => $Message];

        return true;
    }
}

if (!function_exists('IPS_GetObject')) {
    /**
     * @return array{ObjectID: int, ObjectIsHidden: bool}
     */
    function IPS_GetObject(int $ObjectID): array
    {
        return ['ObjectID' => $ObjectID, 'ObjectIsHidden' => SymconRuntime::$hiddenObjects[$ObjectID] ?? false];
    }
}

if (!function_exists('IPS_SetHidden')) {
    function IPS_SetHidden(int $ObjectID, bool $Hidden): bool
    {
        SymconRuntime::$hiddenObjects[$ObjectID] = $Hidden;

        return true;
    }
}

if (!function_exists('IPS_GetName')) {
    function IPS_GetName(int $ObjectID): string
    {
        if (isset(SymconRuntime::$instanceNames[$ObjectID])) {
            return SymconRuntime::$instanceNames[$ObjectID];
        }

        foreach (SymconRuntime::$variables as $vars) {
            foreach ($vars as $var) {
                if ($var['id'] === $ObjectID) {
                    return (string) $var['name'];
                }
            }
        }

        return '';
    }
}

if (!function_exists('IPS_SetName')) {
    function IPS_SetName(int $ObjectID, string $Name): bool
    {
        foreach (SymconRuntime::$variables as $instanceId => $vars) {
            foreach ($vars as $ident => $var) {
                if ($var['id'] === $ObjectID) {
                    SymconRuntime::$variables[$instanceId][$ident]['name'] = $Name;

                    return true;
                }
            }
        }

        return false;
    }
}

if (!class_exists('IPSModuleStrict')) {
    class IPSModuleStrict
    {
        protected int $InstanceID;

        public function __construct(int $InstanceID = 0)
        {
            $this->InstanceID = $InstanceID;
        }

        public function Create(): void
        {
        }

        public function ApplyChanges(): void
        {
        }

        public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
        {
        }

        public function ForwardData(string $JSONString): string
        {
            return '';
        }

        public function ReceiveData(string $JSONString): string
        {
            return '';
        }

        public function RequestAction(string $Ident, mixed $Value): void
        {
        }

        public function GetConfigurationForm(): string
        {
            return '{}';
        }

        public function GetCompatibleParents(): string
        {
            return '{}';
        }

        protected function RegisterPropertyString(string $Name, string $DefaultValue): void
        {
            SymconRuntime::$properties[$this->InstanceID][$Name] ??= $DefaultValue;
        }

        protected function RegisterPropertyInteger(string $Name, int $DefaultValue): void
        {
            SymconRuntime::$properties[$this->InstanceID][$Name] ??= $DefaultValue;
        }

        protected function RegisterPropertyBoolean(string $Name, bool $DefaultValue): void
        {
            SymconRuntime::$properties[$this->InstanceID][$Name] ??= $DefaultValue;
        }

        protected function ReadPropertyString(string $Name): string
        {
            return (string) (SymconRuntime::$properties[$this->InstanceID][$Name] ?? '');
        }

        protected function ReadPropertyInteger(string $Name): int
        {
            return (int) (SymconRuntime::$properties[$this->InstanceID][$Name] ?? 0);
        }

        protected function ReadPropertyBoolean(string $Name): bool
        {
            return (bool) (SymconRuntime::$properties[$this->InstanceID][$Name] ?? false);
        }

        protected function RegisterAttributeString(string $Name, string $DefaultValue): void
        {
            SymconRuntime::$attributes[$this->InstanceID][$Name] ??= $DefaultValue;
        }

        protected function RegisterAttributeInteger(string $Name, int $DefaultValue): void
        {
            SymconRuntime::$attributes[$this->InstanceID][$Name] ??= $DefaultValue;
        }

        protected function ReadAttributeString(string $Name): string
        {
            return (string) (SymconRuntime::$attributes[$this->InstanceID][$Name] ?? '');
        }

        protected function ReadAttributeInteger(string $Name): int
        {
            return (int) (SymconRuntime::$attributes[$this->InstanceID][$Name] ?? 0);
        }

        protected function WriteAttributeString(string $Name, string $Value): void
        {
            SymconRuntime::$attributes[$this->InstanceID][$Name] = $Value;
        }

        protected function WriteAttributeInteger(string $Name, int $Value): void
        {
            SymconRuntime::$attributes[$this->InstanceID][$Name] = $Value;
        }

        protected function SetBuffer(string $Name, string $Data): void
        {
            SymconRuntime::$buffers[$this->InstanceID][$Name] = $Data;
        }

        protected function LogMessage(string $Message, int $Type): bool
        {
            SymconRuntime::$moduleLog[] = ['id' => $this->InstanceID, 'message' => $Message, 'type' => $Type];

            return true;
        }

        protected function GetBuffer(string $Name): string
        {
            return SymconRuntime::$buffers[$this->InstanceID][$Name] ?? '';
        }

        protected function RegisterTimer(string $Ident, int $Milliseconds, string $ScriptText): void
        {
            SymconRuntime::$timers[$this->InstanceID][$Ident] = [
                'interval' => $Milliseconds,
                'script' => $ScriptText,
            ];
        }

        protected function SetTimerInterval(string $Ident, int $Milliseconds): void
        {
            SymconRuntime::$timers[$this->InstanceID][$Ident]['interval'] = $Milliseconds;
        }

        protected function RegisterMessage(int $SenderID, int $Message): void
        {
        }

        protected function SetStatus(int $Status): void
        {
            SymconRuntime::$instanceStatus[$this->InstanceID] = $Status;
        }

        protected function GetStatus(): int
        {
            return SymconRuntime::$instanceStatus[$this->InstanceID] ?? IS_ACTIVE;
        }

        protected function HasActiveParent(): bool
        {
            $parentId = SymconRuntime::$instanceParents[$this->InstanceID] ?? 0;
            if ($parentId <= 0) {
                return false;
            }

            return (SymconRuntime::$instanceStatus[$parentId] ?? IS_INACTIVE) === IS_ACTIVE;
        }

        protected function SetReceiveDataFilter(string $RequiredRegexMatch): void
        {
            SymconRuntime::$receiveDataFilters[$this->InstanceID] = $RequiredRegexMatch;
        }

        protected function SendDataToChildren(string $Data): array
        {
            SymconRuntime::routeDataToChildren($this->InstanceID, $Data);

            return [];
        }

        protected function SendDataToParent(string $Data): string
        {
            return SymconRuntime::routeDataToParent($this->InstanceID, $Data);
        }

        protected function MaintainVariable(
            string $Ident,
            string $Name,
            int $Type,
            mixed $Presentation,
            int $Position,
            bool $Keep,
        ): void {
            if (!$Keep) {
                $existingId = SymconRuntime::$variables[$this->InstanceID][$Ident]['id'] ?? null;
                if ($existingId !== null && IPS_HasChildren($existingId)) {
                    trigger_error('Cannot delete variable if it has child objects', E_USER_WARNING);

                    return;
                }
                unset(SymconRuntime::$variables[$this->InstanceID][$Ident]);

                return;
            }

            if (isset(SymconRuntime::$variables[$this->InstanceID][$Ident])) {
                SymconRuntime::$variables[$this->InstanceID][$Ident]['presentation'] = $Presentation;
                SymconRuntime::$variables[$this->InstanceID][$Ident]['position'] = $Position;

                return;
            }

            $defaultVal = match ($Type) {
                VARIABLETYPE_BOOLEAN => false,
                VARIABLETYPE_INTEGER => 0,
                VARIABLETYPE_FLOAT => 0.0,
                default => '',
            };

            SymconRuntime::$variables[$this->InstanceID][$Ident] = [
                'id' => SymconRuntime::$nextObjectId++,
                'name' => $Name,
                'type' => $Type,
                'presentation' => $Presentation,
                'position' => $Position,
                'value' => $defaultVal,
                'action' => false,
            ];
        }

        protected function MaintainAction(string $Ident, bool $Keep): void
        {
            if (isset(SymconRuntime::$variables[$this->InstanceID][$Ident])) {
                SymconRuntime::$variables[$this->InstanceID][$Ident]['action'] = $Keep;
            }
        }

        protected function EnableAction(string $Ident): void
        {
            $this->MaintainAction($Ident, true);
        }

        protected function DisableAction(string $Ident): void
        {
            $this->MaintainAction($Ident, false);
        }

        protected function GetIDForIdent(string $Ident): int|false
        {
            if (isset(SymconRuntime::$variables[$this->InstanceID][$Ident]['id'])) {
                return SymconRuntime::$variables[$this->InstanceID][$Ident]['id'];
            }

            trigger_error(sprintf('Object with ident %s could not be found', $Ident), E_USER_WARNING);

            return false;
        }

        protected function GetValue(string $Ident): mixed
        {
            return SymconRuntime::$variables[$this->InstanceID][$Ident]['value'] ?? null;
        }

        protected function SetValue(string $Ident, mixed $Value): void
        {
            if (isset(SymconRuntime::$variables[$this->InstanceID][$Ident])) {
                SymconRuntime::$variables[$this->InstanceID][$Ident]['value'] = $Value;
            }
        }

        protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): void
        {
            SymconRuntime::$formFieldUpdates[$this->InstanceID][] = [
                'field' => $Field,
                'parameter' => $Parameter,
                'value' => $Value,
            ];
        }

        protected function Translate(string $Text): string
        {
            return $Text;
        }

        protected function SendDebug(string $Message, string $Data, int $Format): void
        {
            SymconRuntime::$debugLog[] = ['id' => $this->InstanceID, 'message' => $Message, 'data' => $Data];
        }
    }
}

if (!class_exists('IPSModule')) {
    class IPSModule
    {
        protected int $InstanceID;

        public function __construct(int $InstanceID = 0)
        {
            $this->InstanceID = $InstanceID;
        }

        protected function SendDebug(string $Message, string $Data, int $Format): void
        {
        }
    }
}
