<?php

namespace Brendigo\Fiskalizacija\Generators\PrateciDokumentiZahtjev;

/**
 * Class representing PrateciDokumentiZahtjevAType
 */
class PrateciDokumentiZahtjevAType
{
    /**
     * Atribut za potrebe digitalnog potpisa, u njega se stavlja referentni na koji se referencira digitalni potpis.
     *
     * @var string $id
     */
    private $id = null;

    /**
     * @var \Brendigo\Fiskalizacija\Generators\ZaglavljeType $zaglavlje
     */
    private $zaglavlje = null;

    /**
     * @var \Brendigo\Fiskalizacija\Generators\PrateciDokumentType $prateciDokument
     */
    private $prateciDokument = null;

    /**
     * @var \Brendigo\Fiskalizacija\Generators\Xmldsig\Signature $signature
     */
    private $signature = null;

    /**
     * Gets as id
     *
     * Atribut za potrebe digitalnog potpisa, u njega se stavlja referentni na koji se referencira digitalni potpis.
     *
     * @return string
     */
    public function getId()
    {
        return $this->id;
    }

    /**
     * Sets a new id
     *
     * Atribut za potrebe digitalnog potpisa, u njega se stavlja referentni na koji se referencira digitalni potpis.
     *
     * @param string $id
     * @return self
     */
    public function setId($id)
    {
        $this->id = $id;
        return $this;
    }

    /**
     * Gets as zaglavlje
     *
     * @return \Brendigo\Fiskalizacija\Generators\ZaglavljeType
     */
    public function getZaglavlje()
    {
        return $this->zaglavlje;
    }

    /**
     * Sets a new zaglavlje
     *
     * @param \Brendigo\Fiskalizacija\Generators\ZaglavljeType $zaglavlje
     * @return self
     */
    public function setZaglavlje(\Brendigo\Fiskalizacija\Generators\ZaglavljeType $zaglavlje)
    {
        $this->zaglavlje = $zaglavlje;
        return $this;
    }

    /**
     * Gets as prateciDokument
     *
     * @return \Brendigo\Fiskalizacija\Generators\PrateciDokumentType
     */
    public function getPrateciDokument()
    {
        return $this->prateciDokument;
    }

    /**
     * Sets a new prateciDokument
     *
     * @param \Brendigo\Fiskalizacija\Generators\PrateciDokumentType $prateciDokument
     * @return self
     */
    public function setPrateciDokument(\Brendigo\Fiskalizacija\Generators\PrateciDokumentType $prateciDokument)
    {
        $this->prateciDokument = $prateciDokument;
        return $this;
    }

    /**
     * Gets as signature
     *
     * @return \Brendigo\Fiskalizacija\Generators\Xmldsig\Signature
     */
    public function getSignature()
    {
        return $this->signature;
    }

    /**
     * Sets a new signature
     *
     * @param \Brendigo\Fiskalizacija\Generators\Xmldsig\Signature $signature
     * @return self
     */
    public function setSignature(?\Brendigo\Fiskalizacija\Generators\Xmldsig\Signature $signature = null)
    {
        $this->signature = $signature;
        return $this;
    }
}

