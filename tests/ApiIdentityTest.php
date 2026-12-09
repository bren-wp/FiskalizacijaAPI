<?php
declare(strict_types=1);

use Brendigo\Fiskalizacija\F1ContractValidator;
use Brendigo\Fiskalizacija\F1Operation;
use Brendigo\Fiskalizacija\Generators\EchoRequest;
use Brendigo\Fiskalizacija\SoapClient;
use Brendigo\Fiskalizacija\XMLSerializer;
use PHPUnit\Framework\TestCase;

final class ApiIdentityTest extends TestCase
{
    public function testComposerAndAllApplicationClassesUseBrendigoNamespace(): void
    {
        $root = dirname(__DIR__);
        $composer = json_decode(file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('brendigo/fiskalizacija', $composer['name']);
        self::assertSame([['name' => 'Brendigo', 'role' => 'Maintainer']], $composer['authors']);
        self::assertSame(['Brendigo\\Fiskalizacija\\' => 'src/'], $composer['autoload']['psr-4']);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/src', FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $relative = substr($file->getPathname(), strlen($root.'/src/'), -4);
                $class = 'Brendigo\\Fiskalizacija\\'.str_replace(DIRECTORY_SEPARATOR, '\\', $relative);
                self::assertTrue(class_exists($class), 'Autoload: '.$class);
            } elseif ($file->getExtension() === 'yml') {
                self::assertStringStartsWith('Brendigo\\Fiskalizacija\\', file_get_contents($file->getPathname()));
            }
        }
    }

    public function testBrendigoJmsMetadataSerializesRealEchoRequest(): void
    {
        $xml = (new XMLSerializer(new EchoRequest('Brendigo API')))->toXml();
        $soap = (new SoapClient(F1Operation::EDUC))->addEnvelope($xml);
        F1ContractValidator::validateSoap($soap);
        $context = \Brendigo\Fiskalizacija\FiscalResponsePolicy::requestContext($soap);
        self::assertSame('Brendigo API', $context['echo']);
        self::assertSame('echo', $context['operation']);
    }

    public function testOperationMappingMatchesBothOriginalWsdlContracts(): void
    {
        foreach (['EDUC' => 10, 'PROD' => 9] as $environment => $count) {
            $doc = new DOMDocument();
            self::assertTrue($doc->load(dirname(__DIR__).'/resources/f1/v1.10/'.$environment.'/wsdl/FiskalizacijaService.wsdl', LIBXML_NONET));
            $xp = new DOMXPath($doc);
            $xp->registerNamespace('w', 'http://schemas.xmlsoap.org/wsdl/');
            $xp->registerNamespace('s', 'http://schemas.xmlsoap.org/wsdl/soap/');
            $operations = $xp->query('//w:portType/w:operation');
            self::assertCount($count, $operations);
            foreach ($operations as $operation) {
                $name = $operation->getAttribute('name');
                $input = explode(':', $xp->query('./w:input', $operation)->item(0)->getAttribute('message'))[1];
                $output = explode(':', $xp->query('./w:output', $operation)->item(0)->getAttribute('message'))[1];
                $request = explode(':', $xp->query('//w:message[@name="'.$input.'"]/w:part')->item(0)->getAttribute('element'))[1];
                $response = explode(':', $xp->query('//w:message[@name="'.$output.'"]/w:part')->item(0)->getAttribute('element'))[1];
                $action = $xp->query('//w:binding/w:operation[@name="'.$name.'"]/s:operation')->item(0)->getAttribute('soapAction');
                self::assertSame(['operation' => $name, 'response' => $response, 'soapAction' => $action], F1Operation::forRequest($request));
            }
        }
    }

    public function testRejectsUnknownOperation(): void
    {
        $this->expectException(RuntimeException::class);
        F1Operation::forRequest('UnknownZahtjev');
    }

    public function testRejectsEducOnlyOperationInProduction(): void
    {
        $this->expectException(RuntimeException::class);
        F1Operation::assertEndpoint(F1Operation::PROD, 'provjera');
    }

    public function testRejectsAmbiguousProductionSoapAction(): void
    {
        $this->expectException(RuntimeException::class);
        F1Operation::assertEndpoint(F1Operation::PROD, 'prijaviRadnoVrijeme');
    }

    public function testRejectsUntrustedFiscalEndpoint(): void
    {
        $this->expectException(RuntimeException::class);
        F1Operation::assertEndpoint('https://example.test', 'racuni');
    }
}
