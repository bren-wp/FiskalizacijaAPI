<?php

namespace Brendigo\Fiskalizacija\Generators\NapojnicaZahtjev;

/**
 * Class representing NapojnicaZahtjevAType
 */
class NapojnicaZahtjevAType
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
     * @var \Brendigo\Fiskalizacija\Generators\RacunNapojnicaType $racun
     */
    private $racun = null;

    /**
     * @var \Brendigo\Fiskalizacija\Generators\Xmldsig\Signature $signature
     */
    private $signature = null;

    public function __construct()
    {
        $this->setId('req-'.bin2hex(random_bytes(16)));
    }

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
     * Gets as racun
     *
     * @return \Brendigo\Fiskalizacija\Generators\RacunNapojnicaType
     */
    public function getRacun()
    {
        return $this->racun;
    }

    /**
     * Sets a new racun
     *
     * @param \Brendigo\Fiskalizacija\Generators\RacunNapojnicaType $racun
     * @return self
     */
    public function setRacun(\Brendigo\Fiskalizacija\Generators\RacunNapojnicaType $racun)
    {
        $this->racun = $racun;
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
