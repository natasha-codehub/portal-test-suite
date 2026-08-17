<?php
/**
 * rec_id: REC-0332
 * intent_id: TI-0332
 * decision: behavior_regressed
 * Cited observations: OBS-4137
 *
 * OBS-4137: Warning: Undefined array key "region_code" in
 * app/code/Venture7/BusinessAccount/Model/CaseLookup.php on line 179 (4 occurrences).
 *
 * Reconciled expected behavior: all delivery-days form fields, including
 * region_code, must be accurately reflected in the assembled Salesforce case
 * data without triggering an undefined-array-key warning during case
 * lookup/creation in Venture7\BusinessAccount\Model\CaseLookup.
 *
 * This unit test exercises CaseLookup::getSearchCaseForSodexo() directly
 * (the method observed indexing $data['region_code'] without an isset/
 * array_key_exists guard) with mocked constructor collaborators so no
 * Magento HTTP/DB bootstrap is required.
 */

namespace Sentinel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Magento\Customer\Model\Session;
use Magento\Customer\Model\Customer;
use Magento\Directory\Model\Region;
use Psr\Log\LoggerInterface;
use Venture7\BusinessAccount\Helper\Salesforce;
use Venture7\BusinessAccount\Helper\Generic;
use Venture7\BusinessAccount\Model\SalesforceManagement;
use Venture7\BusinessAccount\Model\BpRefManagement;
use Venture7\BusinessAccount\Model\CaseLookup;
use Venture7\CorporateCompany\Model\CorporateCompany;

class CaseLookupRegionCodeTest extends TestCase
{
    /**
     * Builds a CaseLookup instance with all constructor collaborators mocked.
     *
     * @param array $bpRefData Data returned by BpRefManagement::getBpRefByCokeIdPostcode
     * @return array{0: CaseLookup, 1: \PHPUnit\Framework\MockObject\MockObject}
     */
    private function buildCaseLookup(array $bpRefData): array
    {
        $session = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->getMock();

        $customer = $this->getMockBuilder(Customer::class)
            ->disableOriginalConstructor()
            ->getMock();

        $region = $this->getMockBuilder(Region::class)
            ->disableOriginalConstructor()
            ->getMock();

        $logger = $this->createMock(LoggerInterface::class);

        $salesforce = $this->getMockBuilder(Salesforce::class)
            ->disableOriginalConstructor()
            ->getMock();

        $genericHelper = $this->getMockBuilder(Generic::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAffiliatePriceProfile', 'getGroupIdByGroupName'])
            ->getMock();

        // Stub price-profile object as returned by Generic::getAffiliatePriceProfile()
        $priceProfileStub = new class {
            public function getPriceProfile()
            {
                return 'BEVSELECT_GROUP';
            }
        };
        $genericHelper->method('getAffiliatePriceProfile')->willReturn($priceProfileStub);
        $genericHelper->method('getGroupIdByGroupName')->willReturn(42);

        $salesforceManagement = $this->getMockBuilder(SalesforceManagement::class)
            ->disableOriginalConstructor()
            ->getMock();

        $bpRefManagement = $this->getMockBuilder(BpRefManagement::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getBpRefByCokeIdPostcode'])
            ->getMock();
        $bpRefManagement->method('getBpRefByCokeIdPostcode')->willReturn($bpRefData);

        // corporateCompany->getCompanyByCokeIdPostcode() returns a company-like
        // object; we make it return itself with getId() = 0 (no conflicting company)
        // so getSearchCaseForSodexo() falls through to the BP Ref lookup branch.
        $corporateCompany = $this->getMockBuilder(CorporateCompany::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCompanyByCokeIdPostcode', 'getId'])
            ->getMock();
        $corporateCompany->method('getCompanyByCokeIdPostcode')->willReturn($corporateCompany);
        $corporateCompany->method('getId')->willReturn(0);

        $caseLookup = new CaseLookup(
            $session,
            $customer,
            $region,
            $logger,
            $salesforce,
            $genericHelper,
            $salesforceManagement,
            $bpRefManagement,
            $corporateCompany
        );

        return [$caseLookup, $genericHelper];
    }

    /**
     * When the BP Ref record correctly includes region_code (as submitted via
     * the delivery-days update form), the resulting case data array must
     * accurately reflect it and the derived group_id.
     */
    public function testRegionCodeIsAccuratelyReflectedInCaseDataWhenPresent(): void
    {
        $regionCode = 'TX-NORTH-01';

        [$caseLookup] = $this->buildCaseLookup([
            'coke_id' => '1002345',
            'postcode' => '75201',
            'region_code' => $regionCode,
        ]);

        $result = $caseLookup->getSearchCaseForSodexo('1002345', '75201');

        $this->assertSame(200, $result['status'], 'Expected a successful lookup status when region_code is present.');
        $this->assertArrayHasKey('region_code', $result, 'Assembled case data must retain region_code from the form/BP Ref record.');
        $this->assertSame($regionCode, $result['region_code'], 'region_code in the assembled case data must match the source record exactly.');
        $this->assertSame(42, $result['group_id'], 'group_id must be correctly derived from region_code via the affiliate price profile.');
    }

    /**
     * Reproduces OBS-4137: a BP Ref record missing the region_code key (as
     * seen in production) must not surface an "Undefined array key
     * region_code" warning while CaseLookup assembles the Salesforce case
     * data. Against the current CaseLookup::getSearchCaseForSodexo()
     * implementation, which directly indexes $data['region_code'] without an
     * isset()/array_key_exists() guard, PHPUnit converts the resulting
     * runtime warning into an error and this test fails -- demonstrating the
     * regression until the guard is added.
     */
    public function testMissingRegionCodeDoesNotTriggerUndefinedArrayKeyWarning(): void
    {
        [$caseLookup] = $this->buildCaseLookup([
            'coke_id' => '1002345',
            'postcode' => '75201',
            // region_code intentionally absent, mirroring the malformed BP Ref
            // record implicated by OBS-4137.
        ]);

        $result = $caseLookup->getSearchCaseForSodexo('1002345', '75201');

        $this->assertIsArray($result, 'Case data assembly must complete and return an array even when region_code is absent.');
        $this->assertArrayHasKey('status', $result, 'Resulting case data must still contain a status field.');
        $this->assertNotSame(500, $result['status'] ?? null, 'A missing region_code must not degrade into a server-error style status.');
    }
}
