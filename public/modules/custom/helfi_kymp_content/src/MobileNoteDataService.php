<?php

declare(strict_types=1);

namespace Drupal\helfi_kymp_content;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\TypedData\Exception\MissingDataException;
use Drupal\Core\TypedData\TypedDataManagerInterface;
use Drupal\Core\Utility\Error;
use Drupal\helfi_api_base\ServiceMap\DTO\Location;
use Drupal\helfi_api_base\ServiceMap\ResidentParkingZoneServiceInterface;
use Drupal\helfi_kymp_content\Paikkatieto\PaikkatietoClient;
use Drupal\helfi_kymp_content\Plugin\DataType\MobileNoteData;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

/**
 * Service for fetching MobileNote data from WFS API.
 */
class MobileNoteDataService implements LoggerAwareInterface {

  use LoggerAwareTrait;

  /**
   * How long ended items are fetched, relative to their end date.
   */
  private const string RETENTION = '-12 months';

  /**
   * The maximum number of features fetched from the API.
   */
  private const int MAX_FEATURES = 10000;

  /**
   * How long a fetched response is used, in seconds.
   *
   * With the retention period, a full re-index runs for hours in one process.
   * A short lifetime keeps it from indexing outdated data, or dropping items
   * that are new since.
   */
  private const int CACHE_TTL = 300;

  /**
   * The items fetched from the API, keyed by ID.
   *
   * @var array<string, \Drupal\helfi_kymp_content\Plugin\DataType\MobileNoteData>|null
   */
  private ?array $items = NULL;

  /**
   * When the items were fetched.
   */
  private int $fetchedAt = 0;

  /**
   * Constructs a new MobileNoteDataService instance.
   */
  public function __construct(
    protected ClientInterface $client,
    protected TypedDataManagerInterface $typedDataManager,
    protected TimeInterface $time,
    protected ConfigFactoryInterface $configFactory,
    protected PaikkatietoClient $paikkatietoClient,
    protected GeometryConverter $geometryConverter,
    protected ResidentParkingZoneServiceInterface $parkingZoneService,
  ) {
  }

  /**
   * Gets MobileNote data.
   *
   * @return array<string, \Drupal\helfi_kymp_content\Plugin\DataType\MobileNoteData>
   *   An array of MobileNote data items, keyed by ID.
   */
  public function getMobileNoteData(): array {
    // Use the current time: a drush batch keeps the same request time.
    $now = $this->time->getCurrentTime();

    if ($this->items !== NULL && $now - $this->fetchedAt < self::CACHE_TTL) {
      return $this->items;
    }

    try {
      $items = $this->fetchFromApi();
    }
    catch (GuzzleException | \InvalidArgumentException $e) {
      if ($this->logger) {
        Error::logException($this->logger, $e);
      }

      return [];
    }

    $this->logger?->info('MobileNote: Fetched @count features from API.', [
      '@count' => count($items),
    ]);

    $this->fetchedAt = $now;

    return $this->items = $items;
  }

  /**
   * Gets the start of the retention period.
   *
   * The API returns items whose end date is on this day or later. Since
   * valid_to is the day after the end date, items with an earlier valid_to
   * are no longer returned.
   *
   * @return int
   *   Midnight in Helsinki, as a timestamp.
   */
  public function getRetentionStart(): int {
    return $this->getRetentionStartDate()->getTimestamp();
  }

  /**
   * Gets the start of the retention period as a date.
   */
  private function getRetentionStartDate(): \DateTimeImmutable {
    return (new \DateTimeImmutable())
      ->setTimestamp($this->time->getCurrentTime())
      ->setTimezone(new \DateTimeZone('Europe/Helsinki'))
      ->setTime(0, 0)
      ->modify(self::RETENTION);
  }

  /**
   * Fetch parking zone data and append to elasticsearch data.
   *
   * @param \Drupal\helfi_kymp_content\Plugin\DataType\MobileNoteData $item
   *   The item that is indexed to elasticsearch.
   *
   * @throws \Drupal\helfi_api_base\ServiceMap\ServiceMapException
   * @throws \InvalidArgumentException
   */
  public function fetchParkingZoneData(MobileNoteData $item): void {
    $geo = $item->get('geometry')->getValue();
    if (!$geo || empty($geo->coordinates)) {
      throw new \InvalidArgumentException(sprintf('MobileNote: Missing geometry coordinates for %s', $item->get('id')->getString()));
    }

    if (!in_array($geo->type, ['multilinestring', 'linestring'])) {
      return;
    }

    // Get all the parking zones and the coordinates.
    $coordinates = $geo->type === 'multilinestring' ? $geo->coordinates : [$geo->coordinates];
    $zoneNames = [];

    // The area can be within multiple parking zones.
    foreach ($coordinates as $coordinate) {
      foreach ($coordinate as $latlon) {
        $data = ['type' => $geo->type, 'coordinates' => $latlon];
        $zone = $this->parkingZoneService->getParkingZone(Location::createFromArray($data));
        if ($zone && !in_array($zone->name, $zoneNames)) {
          $zoneNames[] = $zone->name;
        }
      }
    }

    $item->set('parking_zone_names', $zoneNames);
  }

  /**
   * Enriches the data with street names and postal codes from the Address API.
   *
   * @param \Drupal\helfi_kymp_content\Plugin\DataType\MobileNoteData $item
   *   The item to enrich.
   *
   * @throws \Drupal\helfi_kymp_content\Paikkatieto\Exception
   *   When the geometry type is unsupported or the API call fails.
   * @throws \InvalidArgumentException
   *   When the API key is missing.
   */
  public function enrich(MobileNoteData $item): void {
    $geo = $item->get('geometry')->getValue();
    if (!$geo || empty($geo->coordinates)) {
      throw new \InvalidArgumentException(sprintf('MobileNote: Missing geometry coordinates for %s', $item->get('id')->getString()));
    }

    $results = $this->paikkatietoClient->fetchAddressesForGeometry($geo);

    $streets = [];
    $postal_codes = [];
    foreach ($results as $result) {
      array_push($streets, ...array_filter([
        $result->street->name->fi ?? NULL,
        $result->street->name->sv ?? NULL,
      ]));
      array_push($postal_codes, ...array_filter([
        $result->postal_code_area->postal_code ?? NULL,
      ]));
    }
    $item->set('street_names', array_values(array_unique($streets)));
    $item->set('postal_codes', array_values(array_unique($postal_codes)));

    $address = $item->get('address')->getString();
    $addressInfo = trim($item->get('address_info')->getString());

    // Prefer the address info written by the user over the calculated range.
    $item->set('address', $addressInfo !== ''
      ? AddressRange::resolveFromAddressInfo($address, $addressInfo)
      : AddressRange::resolveFromGeometry($address, $geo, $results)
    );
  }

  /**
   * Fetches features from the MobileNote WFS API.
   *
   * @return array<string, \Drupal\helfi_kymp_content\Plugin\DataType\MobileNoteData>
   *   Array of feature objects.
   *
   * @throws \GuzzleHttp\Exception\GuzzleException
   * @throws \InvalidArgumentException
   */
  protected function fetchFromApi(): array {
    $settings = $this->configFactory->get('helfi_kymp_content.settings');

    if (
      empty($settings->get('wfs_url')) ||
      empty($settings->get('wfs_username')) ||
      empty($settings->get('wfs_password'))
    ) {
      throw new \InvalidArgumentException('MobileNote: Missing API credentials.');
    }

    try {
      $minDate = $this->getRetentionStartDate()->format('Y-m-d');
    }
    catch (\DateMalformedStringException $e) {
      throw new \InvalidArgumentException($e->getMessage(), previous: $e);
    }

    // Return all items where the sign type is "Informaatiotaulu" and
    // validity has not ended before the retention period. Ended items are
    // kept in the index, and the search filters them out.
    $filterXml = <<<XML
<Filter xmlns="http://www.opengis.net/ogc" xmlns:gml="http://www.opengis.net/gml">
  <And>
    <PropertyIsGreaterThanOrEqualTo>
      <PropertyName>voimassaoloLoppu</PropertyName>
      <Literal>{$minDate}</Literal>
    </PropertyIsGreaterThanOrEqualTo>
    <PropertyIsEqualTo>
      <PropertyName>merkinLaatu</PropertyName>
      <Literal>Informaatiotaulu</Literal>
    </PropertyIsEqualTo>
  </And>
</Filter>
XML;

    $response = $this->client->request('GET', $settings->get('wfs_url'), [
      'auth' => [$settings->get('wfs_username'), $settings->get('wfs_password')],
      'query' => [
        'service' => 'WFS',
        'version' => '1.1.0',
        'request' => 'GetFeature',
        'typeName' => 'ppoytakirjaExtranet',
        'outputFormat' => 'application/json',
        'srsName' => 'EPSG:3879',
        'maxFeatures' => self::MAX_FEATURES,
        'filter' => preg_replace('/\s+/', ' ', trim($filterXml)),
      ],
      'timeout' => 30,
    ]);

    $data = json_decode($response->getBody()->getContents(), TRUE);

    $features = $data['features'] ?? [];

    if (count($features) >= self::MAX_FEATURES) {
      $this->logger?->warning('MobileNote: The API response reached the limit of @limit features. Some items are missing.', [
        '@limit' => self::MAX_FEATURES,
      ]);
    }

    // Skip invalid features, so that one bad feature does not prevent
    // indexing all the others.
    $items = [];
    foreach ($features as $feature) {
      try {
        $item = $this->transformFeature($feature);
        $items[$item->get('id')->getString()] = $item;
      }
      catch (\InvalidArgumentException | MissingDataException $e) {
        if ($this->logger) {
          Error::logException($this->logger, $e);
        }
      }
    }

    return $items;
  }

  /**
   * Transforms an API feature to a typed data item.
   *
   * @param array $feature
   *   The feature data from the API.
   */
  protected function transformFeature(array $feature): MobileNoteData {
    $featureId = $feature['id'] ?? NULL;
    if (!$featureId) {
      throw new \InvalidArgumentException('MobileNote: Missing feature ID.');
    }

    $properties = $feature['properties'] ?? [];
    $geometry = $feature['geometry'] ?? [];
    $noticeNumber = is_numeric($properties['nro'] ?? NULL) ? (int) $properties['nro'] : NULL;

    try {
      $item = [
        'id' => $featureId,
        'notice_number' => $noticeNumber,
        'address' => $properties['osoite'] ?? '',
        'reason' => $properties['merkinSyy']['value'] ?? '',
        'valid_from' => $this->dateToTimestamp($properties['voimassaoloAlku'] ?? NULL),
        // We only get date string from mobilenote. We
        // add 24 hours to get the end timestamp.
        'valid_to' => $this->dateToTimestamp($properties['voimassaoloLoppu'] ?? NULL) + 86400,
        'time_range' => $properties['kello'] ?? '',
        'created_at' => $this->dateTimeToTimestamp($properties['luontipvm'] ?? NULL),
        'updated_at' => $this->dateTimeToTimestamp($properties['paivityspvm'] ?? NULL),
        'address_info' => $properties['osoitteenlisatieto'] ?? '',
        'sign_type' => $properties['merkinLaatu']['value'] ?? '',
        'additional_text' => $properties['lisakilvenTeksti'] ?? '',
      ];
    }
    catch (\DateException $e) {
      throw new \InvalidArgumentException("MobileNote: Invalid date", previous: $e);
    }

    // Convert geometry to GeoJSON object.
    if (!empty($geometry['coordinates'])) {
      $item['geometry'] = $this->geometryConverter->convertHelsinkiToWgs84($geometry);
      $item['map_url'] = $noticeNumber ? KarttaUtility::buildUrl($geometry, $noticeNumber) : '';
    }

    $dataDefinition = $this->typedDataManager->createDataDefinition('mobilenote_data');

    /** @var \Drupal\helfi_kymp_content\Plugin\DataType\MobileNoteData $typedData */
    $typedData = $this->typedDataManager->create($dataDefinition);
    $typedData->setValue($item);

    return $typedData;
  }

  /**
   * Converts a date string to timestamp.
   *
   * @param string|null $dateString
   *   The date string (Y-m-d format).
   *
   * @return int|null
   *   The timestamp or NULL.
   *
   * @throws \DateException
   */
  protected function dateToTimestamp(?string $dateString): ?int {
    if (empty($dateString)) {
      throw new \DateMalformedStringException('Empty date string');
    }

    return (new \DateTime($dateString, new \DateTimeZone('Europe/Helsinki')))->getTimestamp();
  }

  /**
   * Converts a datetime string to timestamp.
   *
   * @param string|null $dateTimeString
   *   The datetime string (ISO 8601 format).
   *
   * @return int|null
   *   The timestamp or NULL.
   */
  protected function dateTimeToTimestamp(?string $dateTimeString): ?int {
    if (empty($dateTimeString)) {
      return NULL;
    }
    try {
      return (new \DateTime($dateTimeString, new \DateTimeZone('Europe/Helsinki')))->getTimestamp();
    }
    catch (\DateException) {
      return NULL;
    }
  }

}
