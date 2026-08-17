<?php
/**
 * rec_id: REC-0093
 * intent_id: TI-0093
 * decision: behavior_regressed
 * matched_observations: OBS-4137
 *
 * Reproduces OBS-4137 ("Warning: Undefined array key \"region_code\" in
 * .../Venture7/BusinessAccount/Model/CaseLookup.php on line 179") which fires
 * during the SODEXO Affiliate Unit Number/ZIP account lookup described in
 * TI-0093, and pins down the reconciled expected behavior: region_code/state
 * code must always be present and correctly propagated so it can later be
 * transmitted to Salesforce as a state code (not a full state name), with no
 * undefined-array-key warnings during lookup.
 */

namespace Sentinel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Venture7\BusinessAccount\Model\CaseLookup;
use Venture7\BusinessAccount\Model\BpRefManagement;
use Venture7\BusinessAccount\Model\SalesforceManagement;
use Venture7\BusinessAccount\Helper\Salesforce;
use Venture7\BusinessAccount\Helper\Generic;
use Venture7\CorporateCompany\Model\CorporateCompany;
use Magento\Customer\Model\Session;
use Magento\Customer\Model\Customer;
use Magento\Directory\Model\Region;
use Magento\Framework\DataObject;
use Psr\Log\LoggerInterface;

class CaseLookupSodexoRegionCodeTest extends TestCase
{
    /** @var Session|\PHPUnit\Framework\MockObject\MockObject */
    private $session;

    /** @var Customer|\PHPUnit\Framework\MockObject\MockObject */
    private $customer;

    /** @var Region|\PHPUnit\Framework\MockObject\MockObject */
    private $region;

    /** @var LoggerInterface|\PHPUnit\Framework\MockObject\MockObject */
    private $logger;

    /** @var Salesforce|\PHPUnit\Framework\MockObject\MockObject */
    private $salesforceHelper;

    /** @var Generic|\PHPUnit\Framework\MockObject\MockObject */
    private $genericHelper;

    /** @var SalesforceManagement|\PHPUnit\Framework\MockObject\MockObject */
    private $salesforceManagement;

    /** @var BpRefManagement|\PHPUnit\Framework\MockObject\MockObject */
    private $bpRefManagement;

    /** @var CorporateCompany|\PHPUnit\Framework\MockObject\MockObject */
    private $corporateCompany;

    /** @var bool */
    private $errorHandlerActive = false;

    protected function setUp(): void
    {
        $this->session = $this->createMock(Session::class);
        $this->customer = $this->createMock(Customer::class);
        $this->region = $this->createMock(Region::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->salesforceHelper = $this->createMock(Salesforce::class);
        $this->genericHelper = $this->createMock(Generic::class);
        $this->salesforceManagement = $this->createMock(SalesforceManagement::class);
        $this->bpRefManagement = $this->createMock(BpRefManagement::class);
        $this->corporateCompany = $this->createMock(CorporateCompany::class);
    }

    protected function tearDown(): void
    {
        if ($this->errorHandlerActive) {
            restore_error_handler();
            $this->errorHandlerActive = false;
        }
    }

    private function buildCaseLookup(): CaseLookup
    {
        return new CaseLookup(
            $this->session,
            $this->customer,
            $this->region,
            $this->logger,
            $this->salesforceHelper,
            $this->genericHelper,
            $this->salesforceManagement,
            $this->bpRefManagement,
            $this->corporateCompany
        );
    }

    private function stubNoExistingCompany(): void
    {
        $companyMock = $this->getMockBuilder(DataObject::class)
            ->addMethods(['getId'])
            ->getMock();
        $companyMock->method('getId')->willReturn(null);
        $this->corporateCompany->method('getCompanyByCokeIdPostcode')->willReturn($companyMock);
    }

    /**
     * Reproduces OBS-4137: a BP Ref record found for a valid Unit Number + ZIP
     * that is missing the "region_code" key must NOT raise a PHP
     * "Undefined array key" warning, and the lookup must still resolve a
     * usable region_code/status so Tab 2 prefill and Salesforce state-code
     * transmission can proceed correctly.
     */
    public function testSodexoLookupDoesNotRaiseUndefinedArrayKeyWarningForRegionCode(): void
    {
        $this->stubNoExistingCompany();

        // Simulates the real production condition behind OBS-4137: the BP Ref
        // record found for a valid Unit Number + ZIP lacks a "region_code" key.
        $this->bpRefManagement->method('getBpRefByCokeIdPostcode')->willReturn([
            'coke_id' => '0001234567',
            'postcode' => '75201',
            'company_name' => 'Test Sodexo Unit',
        ]);

        $caughtWarning = null;
        $this->errorHandlerActive = true;
        set_error_handler(function ($errno, $errstr) use (&$caughtWarning) {
            if ($errno === E_WARNING && strpos($errstr, 'region_code') !== false) {
                $caughtWarning = $errstr;
                return true;
            }
            return false;
        });

        $caseLookup = $this->buildCaseLookup();
        $result = $caseLookup->getSearchCaseForSodexo('0001234567', '75201');

        restore_error_handler();
        $this->errorHandlerActive = false;

        $this->assertNull(
            $caughtWarning,
            'CaseLookup::getSearchCaseForSodexo() raised an "Undefined array key ' .
            'region_code" warning (OBS-4137) instead of safely resolving the state/region code.'
        );

        $this->assertArrayHasKey(
            'region_code',
            $result,
            'region_code must always be present in the SODEXO lookup result so it can be ' .
            'transmitted to Salesforce as a state code.'
        );

        $this->assertSame(
            200,
            $result['status'] ?? null,
            'A valid Unit Number/ZIP SODEXO lookup must resolve to status 200 so onboarding ' .
            'proceeds to Tab 2 with prefilled, editable data.'
        );
    }

    /**
     * Happy-path control: when the BP Ref record correctly includes
     * region_code, it must be passed through unchanged to the price-profile
     * lookup helper so the correct SODEXCENT/SODEXNEAST/SODEXSOUTH/SODEXWEST
     * profile and the matching state code are resolved for Salesforce.
     */
    public function testSodexoLookupPropagatesRegionCodeToPriceProfileLookup(): void
    {
        $this->stubNoExistingCompany();

        $this->bpRefManagement->method('getBpRefByCokeIdPostcode')->willReturn([
            'coke_id' => '0001234567',
            'postcode' => '75201',
            'region_code' => 'TX',
        ]);

        $priceProfile = $this->getMockBuilder(DataObject::class)
            ->addMethods(['getPriceProfile'])
            ->getMock();
        $priceProfile->method('getPriceProfile')->willReturn('SODEXSOUTH');

        $this->genericHelper->expects($this->once())
            ->method('getAffiliatePriceProfile')
            ->with('sodexo', 'TX')
            ->willReturn($priceProfile);

        $this->genericHelper->method('getGroupIdByGroupName')
            ->with('SODEXSOUTH')
            ->willReturn(42);

        $caseLookup = $this->buildCaseLookup();
        $result = $caseLookup->getSearchCaseForSodexo('0001234567', '75201');

        $this->assertSame('TX', $result['region_code'] ?? null);
        $this->assertSame(200, $result['status'] ?? null);
        $this->assertSame(42, $result['group_id'] ?? null);
    }
}
