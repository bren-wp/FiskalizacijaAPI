<?php

namespace Brendigo\Fiskalizacija\Generators\PromijeniNacPlacOdgovor;

/**
 * Class representing PromijeniNacPlacOdgovorAType
 */
class PromijeniNacPlacOdgovorAType
{
    /**
     * Atribut za potrebe digitalnog potpisa, u njega se stavlja referentni na koji se referencira digitalni potpis.
     *
     * @var string $id
     */
    private $id = null;

    /**
     * @var \Brendigo\Fiskalizacija\Generators\ZaglavljeOdgovorType $zaglavlje
     */
    private $zaglavlje = null;

    /**
     * Poruka odgovora u slucaju uspjesne prijave promjene.
     *
     * @var \Brendigo\Fiskalizacija\Generators\PorukaOdgovoraType $porukaOdgovora
     */
    private $porukaOdgovora = null;

    /**
     * @var \Brendigo\Fiskalizacija\Generators\GreskaType[] $greske
     */
    private $greske = null;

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
     * @return \Brendigo\Fiskalizacija\Generators\ZaglavljeOdgovorType
     */
    public function getZaglavlje()
    {
        return $this->zaglavlje;
    }

    /**
     * Sets a new zaglavlje
     *
     * @param \Brendigo\Fiskalizacija\Generators\ZaglavljeOdgovorType $zaglavlje
     * @return self
     */
    public function setZaglavlje(\Brendigo\Fiskalizacija\Generators\ZaglavljeOdgovorType $zaglavlje)
    {
        $this->zaglavlje = $zaglavlje;
        return $this;
    }

    /**
     * Gets as porukaOdgovora
     *
     * Poruka odgovora u slucaju uspjesne prijave promjene.
     *
     * @return \Brendigo\Fiskalizacija\Generators\PorukaOdgovoraType
     */
    public function getPorukaOdgovora()
    {
        return $this->porukaOdgovora;
    }

    /**
     * Sets a new porukaOdgovora
     *
     * Poruka odgovora u slucaju uspjesne prijave promjene.
     *
     * @param \Brendigo\Fiskalizacija\Generators\PorukaOdgovoraType $porukaOdgovora
     * @return self
     */
    public function setPorukaOdgovora(?\Brendigo\Fiskalizacija\Generators\PorukaOdgovoraType $porukaOdgovora = null)
    {
        $this->porukaOdgovora = $porukaOdgovora;
        return $this;
    }

    /**
     * Adds as greska
     *
     * @return self
     * @param \Brendigo\Fiskalizacija\Generators\GreskaType $greska
     */
    public function addToGreske(\Brendigo\Fiskalizacija\Generators\GreskaType $greska)
    {
        $this->greske[] = $greska;
        return $this;
    }

    /**
     * isset greske
     *
     * @param int|string $index
     * @return bool
     */
    public function issetGreske($index)
    {
        return isset($this->greske[$index]);
    }

    /**
     * unset greske
     *
     * @param int|string $index
     * @return void
     */
    public function unsetGreske($index)
    {
        unset($this->greske[$index]);
    }

    /**
     * Gets as greske
     *
     * @return \Brendigo\Fiskalizacija\Generators\GreskaType[]
     */
    public function getGreske()
    {
        return $this->greske;
    }

    /**
     * Sets a new greske
     *
     * @param \Brendigo\Fiskalizacija\Generators\GreskaType[] $greske
     * @return self
     */
    public function setGreske(?array $greske = null)
    {
        $this->greske = $greske;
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

