<?php

namespace Brendigo\Fiskalizacija\Generators\ProvjeraZahtjev;

/**
 * Class representing ProvjeraZahtjevAType
 */
class ProvjeraZahtjevAType
{
    /**
     * @var string $id
     */
    private $id = null;

    /**
     * @var \Brendigo\Fiskalizacija\Generators\ZaglavljeType $zaglavlje
     */
    private $zaglavlje = null;

    /**
     * @var \Brendigo\Fiskalizacija\Generators\RacunType $racun
     */
    private $racun = null;

    /**
     * @var \Brendigo\Fiskalizacija\Generators\RacunPDType $racunPD
     */
    private $racunPD = null;

    /**
     * @var \Brendigo\Fiskalizacija\Generators\Xmldsig\Signature $signature
     */
    private $signature = null;

    /**
     * Gets as id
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
     * Gets as racun
     *
     * @return \Brendigo\Fiskalizacija\Generators\RacunType
     */
    public function getRacun()
    {
        return $this->racun;
    }

    /**
     * Sets a new racun
     *
     * @param \Brendigo\Fiskalizacija\Generators\RacunType $racun
     * @return self
     */
    public function setRacun(?\Brendigo\Fiskalizacija\Generators\RacunType $racun = null)
    {
        $this->racun = $racun;
        return $this;
    }

    /**
     * Gets as racunPD
     *
     * @return \Brendigo\Fiskalizacija\Generators\RacunPDType
     */
    public function getRacunPD()
    {
        return $this->racunPD;
    }

    /**
     * Sets a new racunPD
     *
     * @param \Brendigo\Fiskalizacija\Generators\RacunPDType $racunPD
     * @return self
     */
    public function setRacunPD(?\Brendigo\Fiskalizacija\Generators\RacunPDType $racunPD = null)
    {
        $this->racunPD = $racunPD;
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

