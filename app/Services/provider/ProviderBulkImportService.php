<?php

namespace App\Services\provider;

use PhpOffice\PhpSpreadsheet\IOFactory;
use Config\Database;
use App\Services\utility\SlugService;
use App\Models\Seo_model;

class ProviderBulkImportService
{
    protected $db;
    protected Seo_model $seoModel;
    protected SlugService $slugService;

    protected int $chunkSize = 50;
    protected bool $debug = true;

    public function __construct()
    {
        $this->db = Database::connect();
        $this->slugService = new SlugService();
        $this->seoModel = new Seo_model();
    }

    /* ============================================================
     | ENTRY POINT
     ============================================================ */

    public function handle($file, string $mode)
    {
        $sheet = IOFactory::load($file->getTempName());
        [$headers, $rows] = $this->parseCsv($sheet);

        $languages = fetch_details('languages', [], ['id', 'code', 'is_default']);
        $defaultLang = array_filter($languages, fn($lang) => $lang['is_default'] == 1)[0]['code'] ?? 'en';

        foreach (array_chunk($rows, $this->chunkSize) as $index => $chunk) {
            $this->debug("Processing chunk #" . ($index + 1));

            $this->processChunk(
                $chunk,
                $headers,
                $languages,
                $defaultLang,
                $mode
            );
        }

        return successResponse("Providers imported successfully");
    }

    /* ============================================================
     | CORE CHUNK HANDLER
     ============================================================ */

    private function processChunk(array $rows, array $headers, array $languages, string $defaultLang, string $mode)
    {
        $this->db->transStart();

        foreach ($rows as $row) {

            $translations = $this->extractTranslationsFromRow($row, $headers, $languages);
            $seoTranslations = $this->extractSeoTranslationsFromRow($row, $headers, $languages);

            $partnerId = $this->getValue($row, $headers, 'User ID');

            $slug = $this->slugService->resolve(
                $partnerId ? $this->getExistingSlug($partnerId) : null,
                null,
                $translations[$defaultLang]['company_name'] ?? 'provider',
                'partner_details',
                $partnerId
            );

            $provider = $this->buildProviderPayload($row, $headers, $translations, $defaultLang, $slug);
            $user = $this->buildUserPayload($row, $headers, $translations, $defaultLang);

            $this->debug('Prepared payload', compact('provider', 'user'));

            if ($mode === 'insert') {
                $partnerId = $this->insertBatch($user, $provider);
            } else {
                $this->updateBatch($partnerId, $user, $provider);
            }

            $this->saveBulkPartnerTranslations($partnerId, $translations);
            $this->saveBulkPartnerSeoSettings($partnerId, $seoTranslations, $languages);
        }

        $this->db->transComplete();
    }

    /* ============================================================
     | INSERT / UPDATE
     ============================================================ */

    private function insertBatch(array $user, array $provider): int
    {
        $user['password'] = (new \IonAuth\Models\IonAuthModel())
            ->hashPassword($user['password']);

        $this->db->table('users')->insert($user);
        $userId = $this->db->insertID();

        $this->db->table('users_groups')->insert([
            'user_id' => $userId,
            'group_id' => 3
        ]);

        $provider['partner_id'] = $userId;
        $this->db->table('partner_details')->insert($provider);

        return $userId;
    }

    private function updateBatch(int $partnerId, array $user, array $provider)
    {
        $this->db->table('users')->update($user, ['id' => $partnerId]);
        $this->db->table('partner_details')->update($provider, ['partner_id' => $partnerId]);
    }

    /* ============================================================
     | PAYLOAD BUILDERS
     ============================================================ */

    private function buildProviderPayload($row, $headers, $translations, $defaultLang, $slug)
    {
        return [
            'slug' => $slug,
            'company_name' => $translations[$defaultLang]['company_name'],
            'type' => $this->getValue($row, $headers, 'Type'),
            'address' => $this->getValue($row, $headers, 'Address'),
            'is_approved' => $this->getValue($row, $headers, 'Is Approved') ?: 0,
            'tax_number' => $this->getValue($row, $headers, 'Tax Number'),
            'bank_name' => $this->getValue($row, $headers, 'Bank Name'),
        ];
    }

    private function buildUserPayload($row, $headers, $translations, $defaultLang)
    {
        return [
            'username' => $translations[$defaultLang]['username'],
            'email' => $this->getValue($row, $headers, 'Email'),
            'phone' => $this->getValue($row, $headers, 'Phone'),
            'country_code' => '+' . $this->getValue($row, $headers, 'Country Code'),
            'city' => $this->getValue($row, $headers, 'City'),
            'active' => 1
        ];
    }

    /* ============================================================
     | CSV HELPERS
     ============================================================ */

    private function parseCsv($sheet)
    {
        $headers = [];
        foreach ($sheet->rangeToArray('A1:' . $sheet->getHighestColumn() . '1')[0] as $i => $h) {
            $headers[strtolower(trim($h))] = $i;
        }

        $rows = array_filter(array_slice($sheet->toArray(), 1), fn($r) => !empty(array_filter($r)));

        return [$headers, $rows];
    }

    private function getValue(array $row, array $headers, string $key)
    {
        $key = strtolower(trim($key));
        return isset($headers[$key]) && isset($row[$headers[$key]])
            ? trim($row[$headers[$key]])
            : '';
    }

    private function getExistingSlug($partnerId)
    {
        $row = fetch_details('partner_details', ['partner_id' => $partnerId], ['slug']);
        return $row[0]['slug'] ?? null;
    }

    /* ============================================================
     | DEBUG
     ============================================================ */

    private function debug(string $message, array $context = [])
    {
        if ($this->debug) {
            log_message('debug', '[PROVIDER IMPORT] ' . $message . ' ' . json_encode($context));
        }
    }

    /**
     * Extract translation data from Excel row
     * 
     * Processes translation columns from Excel row and organizes them by language and field
     * 
     * @param array $row Excel row data
     * @param array $headers Excel column headers
     * @param array $languages Available languages
     * @return array Translation data organized by language code
     */
    private function extractTranslationsFromRow(array $row, array $headers, array $languages): array
    {
        $translations = [];

        // Initialize translation structure for each language
        foreach ($languages as $language) {
            $translations[$language['code']] = [
                'username' => null,
                'company_name' => null,
                'about' => null,
                'long_description' => null
            ];
        }

        // Map of field names to database columns
        $fieldMapping = [
            'Username' => 'username',
            'Company Name' => 'company_name',
            'About Provider' => 'about',
            'Description' => 'long_description'
        ];

        // Process each header to find translation columns
        foreach ($headers as $index => $header) {
            // Check if this is a translation column
            // Format: "Company Name (en)", "About Provider (ar)", etc.
            if (preg_match('/^(.+?)\s*\(([a-z]{2,3})\)$/i', $header, $matches)) {
                $fieldName = trim($matches[1]);
                $languageCode = strtolower(trim($matches[2]));

                // Check if this field is translatable
                if (isset($fieldMapping[$fieldName])) {
                    $dbField = $fieldMapping[$fieldName];

                    // Check if this language exists
                    $languageExists = false;
                    foreach ($languages as $language) {
                        if ($language['code'] === $languageCode) {
                            $languageExists = true;
                            break;
                        }
                    }

                    if ($languageExists && isset($row[$index])) {
                        // Store the translation value
                        $translations[$languageCode][$dbField] = $row[$index] ?? null;
                    }
                }
            }
        }

        return $translations;
    }

    /**
     * Extract SEO translations from Excel row
     * 
     * Processes SEO translation columns from Excel row and organizes them by language and field
     * 
     * @param array $row Excel row data
     * @param array $headers Excel column headers
     * @param array $languages Available languages
     * @return array SEO translation data organized by language code
     */
    private function extractSeoTranslationsFromRow(array $row, array $headers, array $languages): array
    {
        $seoTranslations = [];

        // Initialize SEO translation structure for each language
        foreach ($languages as $language) {
            $seoTranslations[$language['code']] = [
                'seo_title' => null,
                'seo_description' => null,
                'seo_keywords' => null,
                'seo_schema_markup' => null
            ];
        }

        // Map of SEO field names to database columns
        $seoFieldMapping = [
            'SEO Title' => 'seo_title',
            'SEO Description' => 'seo_description',
            'SEO Keywords' => 'seo_keywords',
            'SEO Schema Markup' => 'seo_schema_markup'
        ];

        // Process each header to find SEO translation columns
        foreach ($headers as $index => $header) {
            // Handle null values to prevent PHP 8.1+ deprecation warnings
            $header = $header ?? '';
            // Check if this is a SEO translation column
            // Format: "SEO Title (en)", "SEO Description (ar)", etc.
            if (!empty($header) && preg_match('/^(.+?)\s*\(([a-z]{2,3})\)$/i', $header, $matches)) {
                $fieldName = trim($matches[1]);
                $languageCode = strtolower(trim($matches[2]));

                // Check if this is a SEO field
                if (isset($seoFieldMapping[$fieldName])) {
                    $dbField = $seoFieldMapping[$fieldName];

                    // Check if this language exists
                    $languageExists = false;
                    foreach ($languages as $language) {
                        if ($language['code'] === $languageCode) {
                            $languageExists = true;
                            break;
                        }
                    }

                    if ($languageExists && isset($row[$index])) {
                        // Store the SEO translation value
                        $value = $row[$index] ?? null;

                        // Process keywords field specially (handle comma-separated or JSON)
                        if ($dbField === 'seo_keywords' && !empty($value)) {
                            $value = $this->parseKeywords($value);
                        }

                        $seoTranslations[$languageCode][$dbField] = !empty($value) ? trim((string)$value) : null;
                    }
                }
            }
        }

        return $seoTranslations;
    }

    /**
     * Save partner translations for bulk operations
     * 
     * Saves translation data to the translated_partner_details table
     * 
     * @param int $partnerId Partner ID
     * @param array $translations Translation data organized by language code
     * @return bool Success status
     */
    private function saveBulkPartnerTranslations(int $partnerId, array $translations): bool
    {
        try {
            // Use PartnerService to save translations
            $partnerService = new \App\Services\PartnerService();

            // Process each language
            foreach ($translations as $languageCode => $translationData) {
                // Only save if at least one field has data
                $hasData = false;
                foreach ($translationData as $value) {
                    if (!empty($value)) {
                        $hasData = true;
                        break;
                    }
                }

                if ($hasData) {
                    // Save translations for this language
                    $result = $partnerService->saveTranslations($partnerId, $languageCode, $translationData);

                    if (!$result) {
                        log_message('error', "Failed to save translations for partner {$partnerId} in language {$languageCode}");
                        return false;
                    }
                }
            }

            return true;
        } catch (\Exception $e) {
            log_message('error', 'Exception in saveBulkPartnerTranslations: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Save SEO settings for bulk provider operations
     * 
     * Saves base SEO settings (default language) to partners_seo_settings table
     * and all language SEO translations to translated_partner_seo_settings table
     * 
     * @param int $partnerId Partner ID
     * @param array $seoTranslations SEO translation data organized by language code
     * @param array $languages Available languages
     * @return bool Success status
     */
    private function saveBulkPartnerSeoSettings(int $partnerId, array $seoTranslations, array $languages): bool
    {
        try {
            // Get default language
            $defaultLanguage = '';
            foreach ($languages as $language) {
                if ($language['is_default'] == 1) {
                    $defaultLanguage = $language['code'];
                    break;
                }
            }

            if (empty($defaultLanguage)) {
                log_message('error', "No default language found for saving SEO settings for partner {$partnerId}");
                return false;
            }

            // Extract default language SEO data for base SEO settings
            $defaultSeoTitle = '';
            $defaultSeoDescription = '';
            $defaultSeoKeywords = '';
            $defaultSeoSchema = '';

            if (!empty($seoTranslations[$defaultLanguage]['seo_title'])) {
                $defaultSeoTitle = trim($seoTranslations[$defaultLanguage]['seo_title']);
            }

            if (!empty($seoTranslations[$defaultLanguage]['seo_description'])) {
                $defaultSeoDescription = trim($seoTranslations[$defaultLanguage]['seo_description']);
            }

            if (!empty($seoTranslations[$defaultLanguage]['seo_keywords'])) {
                $defaultSeoKeywords = trim($seoTranslations[$defaultLanguage]['seo_keywords']);
            }

            if (!empty($seoTranslations[$defaultLanguage]['seo_schema_markup'])) {
                $defaultSeoSchema = trim($seoTranslations[$defaultLanguage]['seo_schema_markup']);
            }

            // Check if any SEO field is filled
            $hasSeoData = !empty($defaultSeoTitle) ||
                !empty($defaultSeoDescription) ||
                !empty($defaultSeoKeywords) ||
                !empty($defaultSeoSchema);

            // Only save base SEO settings if there's data
            if ($hasSeoData) {
                // Set SEO model context for providers
                $this->seoModel->setTableContext('providers');

                // Check if SEO settings already exist
                $existingSettings = $this->seoModel->getSeoSettingsByReferenceId($partnerId);

                // Build SEO data array
                $seoData = [
                    'title'         => $defaultSeoTitle,
                    'description'   => $defaultSeoDescription,
                    'keywords'      => $defaultSeoKeywords,
                    'schema_markup' => $defaultSeoSchema,
                    'partner_id'    => $partnerId,
                    'image'         => $existingSettings['image'] ?? '' // Preserve existing image if any
                ];

                if ($existingSettings) {
                    // Update existing settings
                    $result = $this->seoModel->updateSeoSettings($existingSettings['id'], $seoData);
                    if (!empty($result['error'])) {
                        log_message('error', "Failed to update SEO settings for partner {$partnerId}: " . $result['message']);
                        return false;
                    }
                } else {
                    // Create new settings
                    $result = $this->seoModel->createSeoSettings($seoData);
                    if (!empty($result['error'])) {
                        log_message('error', "Failed to create SEO settings for partner {$partnerId}: " . $result['message']);
                        return false;
                    }
                }
            }

            // Process SEO translations for all languages
            // Restructure data from lang[field] to field[lang] format for processSeoTranslations
            $restructuredSeoData = [];
            $seoFields = ['seo_title', 'seo_description', 'seo_keywords', 'seo_schema_markup'];

            foreach ($seoFields as $field) {
                $restructuredSeoData[$field] = [];
                foreach ($seoTranslations as $languageCode => $fields) {
                    $restructuredSeoData[$field][$languageCode] = $fields[$field] ?? '';
                }
            }

            // Save SEO translations using the existing processSeoTranslations method
            $this->processSeoTranslations($partnerId, $restructuredSeoData);

            return true;
        } catch (\Exception $e) {
            log_message('error', 'Exception in saveBulkPartnerSeoSettings: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Process SEO translations for partner if provided in the request
     * 
     * @param int $partnerId The partner ID
     * @return void
     */
    private function processSeoTranslations(int $partnerId, ?array $translatedFields = null): void
    {
        try {

            // Process SEO translations if data is provided
            if (!empty($translatedFields) && is_array($translatedFields)) {

                // Load the SEO translation model
                $seoTranslationModel = model('TranslatedPartnerSeoSettings_model');

                // Restructure data for the model (convert field[lang] to lang[field] format)
                $restructuredData = $this->restructureTranslatedFieldsForSeoModel($translatedFields);

                // Process and store the SEO translations
                $seoTranslationResult = $seoTranslationModel->processSeoTranslations($partnerId, $restructuredData);

                // Check if SEO translation processing was successful
                if (!$seoTranslationResult['success']) {
                    throw new \Exception('SEO Translation processing failed: ' . json_encode($seoTranslationResult['errors']));
                }
            }
        } catch (\Exception $e) {
            // Log any exceptions but don't fail the operation
            throw new \Exception('Exception in processSeoTranslations for partner ' . $partnerId . ': ' . $e->getMessage());
        }
    }

    /**
     * Restructure translated fields for SEO model
     * Convert from field[lang] format to lang[field] format
     * 
     * @param array $translatedFields Translated fields in field[lang] format
     * @return array Restructured data in lang[field] format
     */
    private function restructureTranslatedFieldsForSeoModel(array $translatedFields): array
    {
        $restructured = [];

        // SEO fields we want to process
        $seoFields = ['seo_title', 'seo_description', 'seo_keywords', 'seo_schema_markup'];

        // Get all available languages from the translated fields
        $languages = [];
        foreach ($seoFields as $field) {
            if (isset($translatedFields[$field]) && is_array($translatedFields[$field])) {
                $languages = array_merge($languages, array_keys($translatedFields[$field]));
            }
        }
        $languages = array_unique($languages);

        // Restructure data: from field[lang] to lang[field]
        foreach ($languages as $languageCode) {
            $restructured[$languageCode] = [];

            foreach ($seoFields as $field) {
                $value = $translatedFields[$field][$languageCode] ?? '';

                if ($field === 'seo_keywords') {
                    $restructured[$languageCode][$field] = !empty($value)
                        ? $this->parseKeywords($value)
                        : '';
                } else {
                    $restructured[$languageCode][$field] = $value !== null
                        ? $value
                        : '';
                }
            }
            // Keep the language entry even if every field is empty.
            // This lets the translation model overwrite stale values with blanks.
        }


        return $restructured;
    }

    /**
     * Parses meta keywords input from Tagify.
     */
    private function parseKeywords($input): string
    {
        // If input is empty, return empty string
        if (empty($input)) {
            return '';
        }

        // If input is a string, it might be JSON or comma-separated
        if (is_string($input)) {
            // Check if it's a JSON string
            if (json_decode($input, true) !== null) {
                $decoded = json_decode($input, true);
                if (is_array($decoded)) {
                    // Handle array of objects (e.g., [{value: "tag1"}, {value: "tag2"}])
                    $tags = array_map(function ($item) {
                        return is_array($item) && isset($item['value']) ? trim($item['value']) : trim($item);
                    }, $decoded);
                    return implode(',', $tags);
                }
            }
            // Treat as comma-separated string
            return trim($input);
        }

        // If input is an array
        if (is_array($input)) {
            // Handle case where array contains a single JSON string (e.g., ['[{value: "tag1"}, {value: "tag2"}]'])
            if (count($input) === 1 && is_string($input[0]) && json_decode($input[0], true) !== null) {
                $decoded = json_decode($input[0], true);
                if (is_array($decoded)) {
                    $tags = array_map(function ($item) {
                        return is_array($item) && isset($item['value']) ? trim($item['value']) : trim($item);
                    }, $decoded);
                    return implode(',', $tags);
                }
            }
            // Handle array of objects (e.g., [{value: "tag1"}, {value: "tag2"}])
            $tags = array_map(function ($item) {
                return is_array($item) && isset($item['value']) ? trim($item['value']) : trim($item);
            }, $input);
            return implode(',', $tags);
        }

        // Fallback: return empty string for unexpected input
        return '';
    }
}
