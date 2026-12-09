<?php

namespace Brendigo\Fiskalizacija\Generators;

/**
 * Class representing PorezNaPotrosnjuType
 *
 *
 * XSD Type: PorezNaPotrosnjuType
 */
class PorezNaPotrosnjuType
{
    /**
     * @var \Brendigo\Fiskalizacija\Generators\PorezType[] $porez
     */
    private $porez = [
        
    ];

    /**
     * Adds as porez
     *
     * @return self
     * @param \Brendigo\Fiskalizacija\Generators\PorezType $porez
     */
    public function addToPorez(\Brendigo\Fiskalizacija\Generators\PorezType $porez)
    {
        $this->porez[] = $porez;
        return $this;
    }

    /**
     * isset porez
     *
     * @param int|string $index
     * @return bool
     */
    public function issetPorez($index)
    {
        return isset($this->porez[$index]);
    }

    /**
     * unset porez
     *
     * @param int|string $index
     * @return void
     */
    public function unsetPorez($index)
    {
        unset($this->porez[$index]);
    }

    /**
     * Gets as porez
     *
     * @return \Brendigo\Fiskalizacija\Generators\PorezType[]
     */
    public function getPorez()
    {
        return $this->porez;
    }

    /**
     * Sets a new porez
     *
     * @param \Brendigo\Fiskalizacija\Generators\PorezType[] $porez
     * @return self
     */
    public function setPorez(array $porez)
    {
        $this->porez = $porez;
        return $this;
    }
}

