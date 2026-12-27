<?php
declare(strict_types=1);
namespace App\CPayersEurope\Command;
use App\CPayersEurope\Application\EuropeConfiguration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument,InputInterface};
use Symfony\Component\Console\Output\OutputInterface;
#[AsCommand(name:'cachemed:c-payers-europe:configure')]
final class ConfigureEuropeCommand extends Command {
 public function __construct(private readonly EuropeConfiguration $config){parent::__construct();}
 protected function configure():void{$this->addArgument('action',InputArgument::REQUIRED)->addArgument('file',InputArgument::REQUIRED);}
 protected function execute(InputInterface $i,OutputInterface $o):int{
  try{$f=(string)$i->getArgument('file');if(!is_file($f)||filesize($f)>8192)throw new \RuntimeException();
   $v=json_decode((string)file_get_contents($f),true,12,JSON_THROW_ON_ERROR);if(!is_array($v))throw new \RuntimeException();
   $o->writeln(json_encode($this->config->apply((string)$i->getArgument('action'),$v),JSON_THROW_ON_ERROR));return Command::SUCCESS;
  }catch(\Throwable){$o->writeln('Country route configuration rejected or unavailable');return Command::FAILURE;}
 }
}
