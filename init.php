<?php
/*
 * Запрет на привязку одного водителя к нескольким автомобилям
 */
if (file_exists($_SERVER["DOCUMENT_ROOT"] . "/local/php_interface/autoload.php")) {
    require_once $_SERVER["DOCUMENT_ROOT"] . "/local/php_interface/autoload.php";
}

AddEventHandler("iblock", "OnBeforeIBlockElementAdd", "checkUniqueDriver");
AddEventHandler("iblock", "OnBeforeIBlockElementUpdate", "checkUniqueDriver");

function checkUniqueDriver(&$arFields)
{
    if ($arFields["IBLOCK_ID"] != 6) {
        return true;
    }
    
    $driverId = 0;
    
    if (is_array($arFields["PROPERTY_VALUES"])) {
        foreach ($arFields["PROPERTY_VALUES"] as $propId => $value) {
            $prop = CIBlockProperty::GetByID($propId)->Fetch();
            
            if ($prop && $prop['CODE'] == 'DRIVER') {
                if (is_array($value)) {
                    $firstValue = reset($value);
                    $driverId = is_array($firstValue)
                        ? intval($firstValue['VALUE'] ?? 0)
                        : intval($firstValue ?? 0);
                } else {
                    $driverId = intval($value);
                }
                
                break;
            }
        }
    }
    
    if (!$driverId) {
        return true;
    }
    
    $filter = [
        'IBLOCK_ID' => 6,
        'PROPERTY_DRIVER' => $driverId,
    ];
    
    if (!empty($arFields['ID'])) {
        $filter['!ID'] = $arFields['ID'];
    }
    
    $rsCars = CIBlockElement::GetList(
        [],
        $filter,
        false,
        ['nTopCount' => 1],
        ['ID']
    );
    
    if ($rsCars->Fetch()) {
        global $APPLICATION;
        
        $APPLICATION->ThrowException("Этот водитель уже закреплен за другой машиной!");
        
        return false;
    }
    
    return true;
}