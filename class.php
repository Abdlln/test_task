<?php

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true) {
    die();
}

class CarsAvailableComponent extends CBitrixComponent
{
    const HL_COMFORT_ID = 6;
    const HL_POSITIONS_ID = 8;
    const IB_DRIVERS_ID = 5;
    const IB_CARS_ID = 6;
    const IB_BOOKINGS_ID = 7;

    public function executeComponent()
    {
        if (!$this->checkAuthorization()) {
            return;
        }

        $timeStart = $this->getTimeParam('time_start');
        $timeEnd = $this->getTimeParam('time_end');

        if (!$timeStart || !$timeEnd) {
            $this->arResult['SHOW_FORM'] = true;
            $this->arResult['ERROR'] = 'Пожалуйста, укажите время начала и окончания поездки в параметрах URL';
            $this->IncludeComponentTemplate();
            return;
        }

        if (!$this->validateDates($timeStart, $timeEnd)) {
            $this->arResult['ERROR'] = 'Дата окончания должна быть позже даты начала';
            $this->IncludeComponentTemplate();
            return;
        }

        $positionData = $this->getUserPosition();

        if (!$positionData) {
            $this->setError("Не удалось определить вашу должность");
            return;
        }

        $allowedCategoryIds = $positionData['UF_ALLOWED_CATEGORIES'] ?? null;

        if (!empty($allowedCategoryIds)) {
            if (is_string($allowedCategoryIds) && strpos($allowedCategoryIds, ',') !== false) {
                $allowedCategoryIds = array_map('intval', explode(',', $allowedCategoryIds));
            } elseif (is_string($allowedCategoryIds)) {
                $allowedCategoryIds = [(int) $allowedCategoryIds];
            } elseif (!is_array($allowedCategoryIds)) {
                $allowedCategoryIds = [(int) $allowedCategoryIds];
            }
        }

        if (empty($allowedCategoryIds)) {
            $this->setError("Для вашей должности нет доступных категорий авто");
            return;
        }

        $cars = $this->getCarsByCategories($allowedCategoryIds);

        $freeCars = $this->filterFreeCars($cars, $timeStart, $timeEnd);

        $this->arResult['ITEMS'] = $freeCars;
        $this->arResult['TIME_START'] = $timeStart;
        $this->arResult['TIME_END'] = $timeEnd;

        $this->IncludeComponentTemplate();
    }

    private function validateDates($timeStart, $timeEnd)
    {
        $startMySQL = $this->convertDateToMySQL($timeStart);
        $endMySQL = $this->convertDateToMySQL($timeEnd);
        
        if (!$startMySQL || !$endMySQL) {
            return false;
        }
        
        return $startMySQL < $endMySQL;
    }

    private function checkAuthorization()
    {
        global $USER;
        if (!$USER->IsAuthorized()) {
            $this->setError("Пожалуйста, авторизуйтесь для доступа к бронированию");
            return false;
        }
        return true;
    }

    private function getTimeParam($paramName)
    {
        $value = $_GET[$paramName] ?? null;
        return $value;
    }

    private function getUserPosition()
    {
        global $USER;
        $userId = $USER->GetID();

        $rsUser = CUser::GetByID($userId);
        $arUser = $rsUser->Fetch();

        $positionId = $arUser['UF_POSITION'] ?? null;
        if (!$positionId) {
            return null;
        }

        $hlblock = \Bitrix\Highloadblock\HighloadBlockTable::getList([
            'filter' => ['ID' => self::HL_POSITIONS_ID]
        ])->fetch();

        if (!$hlblock) {
            return null;
        }

        $entity = \Bitrix\Highloadblock\HighloadBlockTable::compileEntity($hlblock);
        $entityClass = $entity->getDataClass();
        $positionData = $entityClass::getByPrimary($positionId)->fetch();

        return $positionData;
    }

    private function getCarsByCategories($categoryIds)
    {
        $cars = [];
        $rsCars = CIBlockElement::GetList(
            ['NAME' => 'ASC'],
            [
                'IBLOCK_ID' => self::IB_CARS_ID,
                'ACTIVE' => 'Y',
                'PROPERTY_COMFORT_CATEGORY' => $categoryIds
            ],
            false,
            false,
            ['ID', 'NAME', 'PROPERTY_COMFORT_CATEGORY', 'PROPERTY_DRIVER', 'PROPERTY_LICENSE_PLATE']
        );

        while ($arCar = $rsCars->Fetch()) {
            $cars[] = $arCar;
        }

        return $cars;
    }

    private function filterFreeCars($cars, $timeStart, $timeEnd)
    {
        $freeCars = [];

        foreach ($cars as $car) {
            $carId = $car['ID'];

            $isBusy = $this->isCarBusy($carId, $timeStart, $timeEnd);

            if (!$isBusy) {
                $driverId = $car['PROPERTY_DRIVER_VALUE'] ?? null;
                $driverData = $this->getDriverData($driverId);

                $categoryId = $car['PROPERTY_COMFORT_CATEGORY_VALUE'] ?? null;
                $comfortName = $this->getComfortCategoryName($categoryId);

                $freeCars[] = [
                    'CAR_ID' => $car['ID'],
                    'CAR_NAME' => $car['NAME'],
                    'COMFORT_CATEGORY' => $comfortName,
                    'LICENSE_PLATE' => $car['PROPERTY_LICENSE_PLATE_VALUE'] ?? '',
                    'DRIVER_ID' => $driverId,
                    'DRIVER_NAME' => $driverData['NAME'],
                    'DRIVER_PHONE' => $driverData['PHONE'],
                ];
            }
        }

        return $freeCars;
    }

    private function isCarBusy($carId, $timeStart, $timeEnd)
    {
        $timeStart = $this->convertDateToMySQL($timeStart);
        $timeEnd = $this->convertDateToMySQL($timeEnd);

        $rsBookings = CIBlockElement::GetList(
            [],
            [
                'IBLOCK_ID' => self::IB_BOOKINGS_ID,
                'PROPERTY_CAR' => $carId,
                'ACTIVE' => 'Y'
            ],
            false,
            false,
            ['ID', 'PROPERTY_DATETIME_START', 'PROPERTY_DATETIME_END', 'PROPERTY_STATUS']
        );

        while ($arBooking = $rsBookings->Fetch()) {
            $status = $arBooking['PROPERTY_STATUS_VALUE'];

            if ($status === 'cancelled' || $status === 'Отменена') {
                continue;
            }

            $bookingStart = $this->convertDateToMySQL($arBooking['PROPERTY_DATETIME_START_VALUE']);
            $bookingEnd = $this->convertDateToMySQL($arBooking['PROPERTY_DATETIME_END_VALUE']);

            if (!$bookingStart || !$bookingEnd) {
                continue;
            }

            if ($bookingStart < $timeEnd && $bookingEnd > $timeStart) {
                return true;
            }
        }

        return false;
    }

    private function convertDateToMySQL($date)
    {
        if (empty($date)) {
            return null;
        }

        $date = trim($date);

        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $date)) {
            return $date;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})$/', $date, $matches)) {
            return $matches[1] . ' ' . $matches[2] . ':00';
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})$/', $date, $matches)) {
            return $matches[1] . ' ' . $matches[2];
        }

        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4}) (\d{2}:\d{2}:\d{2})$/', $date, $matches)) {
            return "{$matches[3]}-{$matches[2]}-{$matches[1]} {$matches[4]}";
        }

        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $date, $matches)) {
            return "{$matches[3]}-{$matches[2]}-{$matches[1]} 00:00:00";
        }

        $timestamp = strtotime($date);
        if ($timestamp) {
            return date('Y-m-d H:i:s', $timestamp);
        }

        return $date;
    }

    private function getPropertyId($iblockId, $propertyCode)
    {
        $rsProp = CIBlockProperty::GetList([], ['IBLOCK_ID' => $iblockId, 'CODE' => $propertyCode]);
        $arProp = $rsProp->Fetch();
        return $arProp['ID'] ?? null;
    }

    private function getStatusId($statusCode)
    {
        $rsProp = CIBlockProperty::GetList([], ['IBLOCK_ID' => self::IB_BOOKINGS_ID, 'CODE' => 'STATUS']);
        $arProp = $rsProp->Fetch();
        if (!$arProp) {
            return null;
        }

        $rsEnum = CIBlockPropertyEnum::GetList([], ['PROPERTY_ID' => $arProp['ID'], 'XML_ID' => $statusCode]);
        $arEnum = $rsEnum->Fetch();
        return $arEnum['ID'] ?? null;
    }

    private function getDriverData($driverId)
    {
        if (!$driverId) {
            return ['NAME' => 'Не указан', 'PHONE' => ''];
        }

        $rsDriver = CIBlockElement::GetList(
            [],
            ['IBLOCK_ID' => self::IB_DRIVERS_ID, 'ID' => $driverId],
            false,
            false,
            ['ID', 'NAME', 'PROPERTY_PHONE']
        );

        $arDriver = $rsDriver->Fetch();

        return [
            'NAME' => $arDriver['NAME'] ?? 'Не указан',
            'PHONE' => $arDriver['PROPERTY_PHONE_VALUE'] ?? ''
        ];
    }

    private function getComfortCategoryName($categoryId)
    {
        if (!$categoryId) {
            return 'Не указана';
        }

        $hlblock = \Bitrix\Highloadblock\HighloadBlockTable::getList([
            'filter' => ['ID' => self::HL_COMFORT_ID]
        ])->fetch();

        if (!$hlblock) {
            return 'Не указана';
        }

        $entity = \Bitrix\Highloadblock\HighloadBlockTable::compileEntity($hlblock);
        $entityClass = $entity->getDataClass();
        $categoryData = $entityClass::getByPrimary($categoryId)->fetch();

        return $categoryData['UF_NAME'] ?? 'Не указана';
    }

    private function setError($message)
    {
        $this->arResult['ERROR'] = $message;
        ShowError($message);
    }
}