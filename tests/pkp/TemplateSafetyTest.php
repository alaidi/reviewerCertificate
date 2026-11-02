<?php

/**
 * @file plugins/generic/reviewerCertificate/tests/pkp/TemplateSafetyTest.php
 *
 * Copyright (c) 2026 Abdul Hadi Mohammed Alaidi
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class TemplateSafetyTest
 *
 * @brief Static checks on the templates and the source files.
 */

namespace APP\plugins\generic\reviewerCertificate\tests\pkp;

use PKP\tests\PKPTestCase;

class TemplateSafetyTest extends PKPTestCase
{
    /** @return string[] */
    protected function templates(): array
    {
        return glob(dirname(__DIR__, 2) . '/templates/*.tpl') ?: [];
    }

    public function testFormsPostWithACsrfToken(): void
    {
        $this->assertNotEmpty($this->templates());
        foreach ($this->templates() as $file) {
            $source = (string) file_get_contents($file);
            if (preg_match('/<form\b[^>]*method="post"/i', $source)) {
                $this->assertStringContainsString('{csrf}', $source, basename($file) . ' posts without a CSRF token.');
            }
        }
    }

    public function testTranslationsInAttributesAreEscaped(): void
    {
        // {translate key="x"|escape} escapes the key, not the translation.
        foreach ($this->templates() as $file) {
            $this->assertSame(0, preg_match('/\{translate key="[^"]+"\|escape\}/', (string) file_get_contents($file)), basename($file));
        }
    }

    public function testNoCoreTemplateIsReplaced(): void
    {
        foreach (glob(dirname(__DIR__, 2) . '/*.php') as $file) {
            $source = (string) file_get_contents($file);
            $this->assertSame(0, preg_match("/Hook(Registry)?::(add|register)\\(\\s*'TemplateResource::getFilename'/", $source), basename($file) . ' replaces a core template.');
        }
    }

    public function testSourceHasTheStandardHeader(): void
    {
        $root = dirname(__DIR__, 2);
        $files = array_merge(glob($root . '/*.php'), glob($root . '/classes/*.php'), glob($root . '/controllers/*.php'), glob(__DIR__ . '/*.php'));
        foreach ($files as $file) {
            $this->assertStringContainsString('Copyright (c) 2026 Abdul Hadi Mohammed Alaidi', (string) file_get_contents($file), basename($file) . ' lacks the header.');
        }
    }
}
