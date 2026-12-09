# ISO Schematron compiler

Izvor: https://github.com/Schematron/schematron/tree/77dcd36c53d12ed786c144ece3b2af7694abdc56/trunk/schematron/code

Izvorni XSLT i licencne obavijesti ostaju očuvani. Ovaj vanjski compiler nije dio Brendigo autorstva.

HR paket ima jedan verificirani lokalni include. Brendigo API ga proširuje DOM uvozom izvornog patterna, bez promjene izraza, kako bi izbjegao kvadratnu potrošnju memorije starog DSDL include procesora na dugom KPD šifrarniku. Preostala dva stupnja ISO compilera i Saxon provjeravaju XPath/XSLT izraze.
