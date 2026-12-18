<?php
declare(strict_types=1);

namespace Magento\Framework\App;

/**
 * Minimal stub for Magento\Framework\App\ProductMetadataInterface used in unit
 * tests: the methods the client metadata header reads.
 */
interface ProductMetadataInterface
{
    /**
     * @return string
     */
    public function getVersion();

    /**
     * @return string
     */
    public function getEdition();

    /**
     * @return string
     */
    public function getName();
}
