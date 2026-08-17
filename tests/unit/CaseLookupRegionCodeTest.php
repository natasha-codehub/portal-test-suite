<?php

namespace Sentinel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Venture7\BusinessAccount\Model\CaseLookup;
use Magento\Customer\Model\Session;
use Magento\Customer\Model\Customer;
use Magento\Directory\Model\Region;
use Psr\Log\LoggerInterface;
use Venture7\BusinessAccount\Helper\Salesforce;
use Venture7\BusinessAccount\Helper\Generic;
use Venture7\BusinessAccount\Model\SalesforceManagement;
use Venture7\BusinessAccount\Model\BpRefManagement;
use Venture7\CorporateCompany\Model\CorporateCompany;

/**
 * rec_id: REC-0092
 * intent_id: TI-0092
 * decision: behavior_regressed
 * OBS: OBS-4137
 *
 * Exercises the real Venture7\BusinessAccount\Model\CaseLookup::getSearchCaseForSodexo
 * method directly (all collaborators mocked -> no HTTP/DB) to prove the state /
 * region-code resolution used for Salesforce Case creation and SODEX* price-profile
 * assignment does not silently break with a PHP "Undefined array key
 * \"region_code\"" warning (CaseLookup.php line ~179, 4 occurrences, latest 2026-08-05),
 * and that when region_code IS resolvable, the correct price-profile group_id is returned.
 */
class CaseLookupRegionCodeTest extends TestCase
{
    /**
     * @param array       $bpRefData BP ref lookup result, with or without 'region_code'
     * @param string|null $groupCode Simulated resolved SODEX* price profile code
     * @param int|null    $groupId   Simulated resolved Magento customer group id
     */
    private function buildCaseLookup(array $bpRefData, ?string $groupCode = null, ?int $groupId = null): CaseLookup
    {
        $session = $this->createMock(Session::class);
        $customer = $this->createMock(Customer::class);
        $region = $this->createMock(Region::class);
        $logger = $this->createMock(LoggerInterface::class);
        $salesforce = $this->createMock(Salesforce::class);
        $generic = $this->createMock(Generic::class);
        $salesforceManagement = $this->createMock(SalesforceManagement::class);
        $bpRefManagement = $this->createMock(BpRefManagement::class);
        $corporateCompany = $this->createMock(CorporateCompany::class);

        // No existing company already claiming this coke id / postcode combo (status !== 409 path)
        $companyStub = $this->getMockBuilder(\stdClass::class)
            ->addMethods(['getId'])
            ->getMock();
        $companyStub->method('getId')->willReturn(0);
        $corporateCompany->method('getCompanyByCokeIdPostcode')->willReturn($companyStub);

        $bpRefManagement->method('getBpRefByCokeIdPostcode')->willReturn($bpRefData);

        // Always stub the price-profile lookup chain (even when region_code is missing)
        // so we isolate the exact regression (the unguarded array access / warning)
        // instead of masking it with an unrelated null-pointer fatal downstream.
        $priceProfileStub = $this->getMockBuilder(\stdClass::class)
            ->addMethods(['getPriceProfile'])
            ->getMock();
        $priceProfileStub->method('getPriceProfile')->willReturn($groupCode);
        $generic->method('getAffiliatePriceProfile')->willReturn($priceProfileStub);
        $generic->method('getGroupIdByGroupName')->willReturn($groupId);

        return new CaseLookup(
            $session,
            $customer,
            $region,
            $logger,
            $salesforce,
            $generic,
            $salesforceManagement,
            $bpRefManagement,
            $corporateCompany
        );
    }

    public function testRegionCodePresentResolvesCorrectSodexPriceProfileGroupId(): void
    {
        $caseLookup = $this->buildCaseLookup(
            ['bp_ref_id' => 5, 'state' => 'TX', 'region_code' => 'SOUTH'],
            'SODEXSOUTH',
            42
        );

        $data = $caseLookup->getSearchCaseForSodexo('COKE123', '75201');

        $this->assertSame(200, $data['status'], 'Expected a 200 status when a matching BP ref with region_code is found.');
        $this->assertArrayHasKey('group_id', $data, 'Expected group_id (SODEX* price profile) to be resolved when region_code is present.');
        $this->assertSame(42, $data['group_id']);
    }

    public function testMissingRegionCodeDoesNotEmitUndefinedArrayKeyWarning(): void
    {
        // Reproduces the exact BP ref shape implicated by OBS-4137: no 'region_code' key.
        $caseLookup = $this->buildCaseLookup(
            ['bp_ref_id' => 7, 'state' => 'TX']
        );

        $capturedWarnings = [];
        set_error_handler(function (int $errno, string $errstr) use (&$capturedWarnings) {
            $capturedWarnings[] = $errstr;
            return true;
        }, E_WARNING);

        try {
            $data = $caseLookup->getSearchCaseForSodexo('COKE999', '75201');
        } finally {
            restore_error_handler();
        }

        foreach ($capturedWarnings as $warning) {
            $this->assertStringNotContainsString(
                'Undefined array key "region_code"',
                $warning,
                'CaseLookup::getSearchCaseForSodexo must not emit an undefined array key warning for region_code (regression from OBS-4137).'
            );
        }

        $this->assertSame(
            200,
            $data['status'],
            'A BP ref match without region_code should still resolve a clean status, not crash the price-profile/state lookup.'
        );
        $this->assertArrayNotHasKey(
            'group_id',
            $data,
            'Without a resolvable region_code, no SODEX* price profile group_id should be fabricated.'
        );
    }
}
