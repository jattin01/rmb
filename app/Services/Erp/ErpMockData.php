<?php

namespace App\Services\Erp;

/**
 * Made-up records with the ERP document's own field names (RMB Integration API v2.0), for the mock ERP and for tests.
 * Nothing here is an RMB record. The same customer code exists in both companies on purpose (the identifier is the
 * company plus the code), mix codes are shared by both companies, and trucks and pumps have a station and division
 * code but no company, as in the real API.
 */
class ErpMockData
{
    public const CUSTOMERS = 620; // more than one page of 500

    /** All records of a resource, in the API's fixed order. sales-orders, delivery-notes and pump-movements are empty: this app does not read them yet. */
    public static function records(string $resource): array
    {
        return match ($resource) {
            'customers'      => self::customers(),
            'projects'       => self::projects(),
            'mixes'          => self::mixes(),
            'truck-mixers'   => self::fleet('MIXER', 'TM', 24),
            'pumps'          => self::fleet('PUMP', 'PM', 8),
            default          => [],
        };
    }

    private static function customers(): array
    {
        $rows = [];
        for ($i = 1; $i <= self::CUSTOMERS; $i++) {
            $company = $i % 2 === 0 ? 'RMBR' : 'RMBG';
            $rows[] = [
                'SALES_CUS_CUSTOMER_CODE' => 'C' . str_pad((string) (intdiv($i + 1, 2)), 5, '0', STR_PAD_LEFT),
                'SALES_CUS_CUSTOMER_NAME' => "Mock Customer {$i}",
                'SALES_CUS_CUSTOMER_FULL_NAME' => "Mock Customer {$i} LLC",
                'SALES_CUS_CUSTOMER_STATUS' => 'ACTIVE',
                'SALES_CUS_PO_BOX' => (string) (1000 + $i),
                'SALES_CUS_ADDRESS' => "Mock street {$i}",
                'SALES_CUS_CITY' => $i % 3 === 0 ? 'Dubai' : 'Sharjah',
                'SALES_CUS_TRADE_LIC_NO' => "TL-{$i}",
                'SALES_CUS_CREDIT_PERIOD' => 30,
                'SALES_CUS_CREDIT_LIMIT' => 50000.5,
                'SALES_EM_EMIRATE_CODE' => 'DXB',
                'SALES_DM_DISTRICT_CODE' => 'D1',
                'SALES_AM_AREA_CODE' => 'A1',
                'SALES_CUS_TAX_VAT_REG_NUMBER' => null,
                'AD_BR_CODE' => $company,
                'AD_TRN_NO' => null,
                'SALES_CUS_CUSTOMER_STATUS_CODE' => '01',
                'SALES_CUS_DELETESTATUS' => 0,
                'SALES_CUS_OFFICE_LOC_MAP' => null,
                'SALES_CUS_LOC_MAP' => null,
            ];
        }

        return $rows;
    }

    private static function projects(): array
    {
        $rows = [];
        for ($i = 1; $i <= 40; $i++) {
            $rows[] = [
                'SALES_PM_PROJECT_CODE' => 'P' . str_pad((string) $i, 5, '0', STR_PAD_LEFT),
                'SALES_PM_PROJECT_NAME' => "Mock Project {$i}",
                'AD_BR_CODE' => $i % 2 === 0 ? 'RMBR' : 'RMBG',
                'SALES_LM_LOCATION_CODE' => 'L' . (($i % 5) + 1),
                'SALES_PM_CITY' => 'Dubai',
                'SALES_PM_LOC_1' => "Plot {$i}",
                'SALES_PM_LOC_2' => null,
                'SALES_PM_LOC_3' => null,
                'SALES_PM_CONTACT_1' => 'Site contact ' . $i,
                'SALES_PM_CONTACT_2' => null,
                'SALES_PM_CONTACT_3' => null,
                'SALES_PM_TELNO_1' => null,
                'SALES_PM_MOBNO_1' => '05012' . str_pad((string) $i, 5, '0', STR_PAD_LEFT),
                'SALES_PM_PROJECT_STATUS' => 'ACTIVE',
                'SALES_PM_DELETESTATUS' => 0,
            ];
        }

        return $rows;
    }

    /** The same product code in both companies. */
    private static function mixes(): array
    {
        $rows = [];
        foreach (['RMBG', 'RMBR'] as $company) {
            foreach (['C30', 'C40', 'C50'] as $n => $grade) {
                $rows[] = [
                    'TECH_PT_PRODUCT_TYPE' => 'RM',
                    'TECH_PM_PRODUCT_CODE' => "MX{$grade}",
                    'TECH_PM_PRODUCT_DESCRIPTION' => "Mock mix {$grade}",
                    'TECH_PM_PRODUCT_REF_CODE' => null,
                    'TECH_PM_GRADE' => $grade,
                    'TECH_PM_STATUS' => 'ACTIVE',
                    'TECH_PM_COMP_STR' => 30 + 10 * $n,
                    'AD_CM_COMPANY_CODE' => $company,
                    'RM_UM_UOM_CODE' => 'M3',
                    'TECH_PM_SLUMP' => 120,
                    'PRODUCT_COMPANY_CODE' => $company,
                    'CONTRACT_COMPANY' => $company,
                ];
            }
        }

        // The same product code in the same company context, for another contract company: a different mix record.
        $rows[] = [
            'TECH_PT_PRODUCT_TYPE' => 'RM', 'TECH_PM_PRODUCT_CODE' => 'MXC30', 'TECH_PM_PRODUCT_DESCRIPTION' => 'Mock mix C30 (RMBR contract)',
            'TECH_PM_PRODUCT_REF_CODE' => null, 'TECH_PM_GRADE' => 'C30', 'TECH_PM_STATUS' => 'ACTIVE', 'TECH_PM_COMP_STR' => 30,
            'AD_CM_COMPANY_CODE' => 'RMBG', 'RM_UM_UOM_CODE' => 'M3', 'TECH_PM_SLUMP' => 120, 'PRODUCT_COMPANY_CODE' => 'RMBG', 'CONTRACT_COMPANY' => 'RMBR',
        ];

        return $rows;
    }

    /** Trucks and pumps: stations and divisions only, no company field. */
    private static function fleet(string $type, string $prefix, int $count): array
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $station = 'S' . (($i % 3) + 1);
            $division = 'D' . (($i % 2) + 1);
            $rows[] = [
                'FA_FAM_ASSET_CODE' => $prefix . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'FA_FAM_ASSET_DESCRIPTION' => "Mock {$type} {$i}",
                'FA_FAM_ASSET_ID' => (string) (7000 + $i),
                'FA_FAM_REF_CODE' => ($type === 'MIXER' ? 'MOCKTM-' : 'MOCKMP-') . (100 + $i),
                'FA_FAM_PLATENO' => 'MOCK ' . (100 + $i),
                'FA_AGM_GROUP_CODE' => 'G1',
                'FA_ASGM_GROUP_CODE' => 'G1',
                'FA_ACM_CATEGORY_CODE' => 'C1',
                'DIVISION_CODE_CURRENT' => $division,
                'SALES_STN_STATION_CODE_CURRENT' => $station,
                'DIVISION_CODE' => $division,
                'FA_FAM_REGISTERED_DIVCODE' => $division,
                // The first unit was registered in station S1 and has been transferred (its current station is the one above).
                'SALES_STN_STATION_CODE' => $i === 1 ? 'S1' : $station,
                'FA_FAM_VEHICLE_TYPE' => $type,
                'FA_FAM_ASSET_TYPE' => $type,
                'FA_FAM_ASSET_STATUS' => 'ACTIVE',
                'FA_FAM_MAKE' => 'Mock Make',
                'FA_FAM_MODEL' => '2024',
                'FA_FAM_LOADING_CAPACITY' => $type === 'MIXER' ? 10 : null,
                'FA_FAM_AGITATING_CAPACITY' => $type === 'MIXER' ? 12 : null,
                'JOB_CARD_STATUS' => null,
            ];
        }

        return $rows;
    }
}
