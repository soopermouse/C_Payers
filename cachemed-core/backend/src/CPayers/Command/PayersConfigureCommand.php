<?php
declare(strict_types=1);
namespace App\CPayers\Command;
use App\CPayers\Application\PayerConfiguration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument,InputInterface};
use Symfony\Component\Console\Output\OutputInterface;
#[AsCommand(name:'cachemed:c-payers:configure',description:'Operator-only C Payers activation or pause')]
final class PayersConfigureCommand extends Command {
 public function __construct(private readonly PayerConfiguration $config){parent::__construct();}
 protected function configure():void{$this->addArgument('action',InputArgument::REQUIRED,'enable or pause')->addArgument('file',InputArgument::REQUIRED,'Local JSON configuration');}
 protected function execute(InputInterface $i,OutputInterface $o):int{
  try{$path=(string)$i->getArgument('file');if(!is_file($path)||filesize($path)>4096)throw new \RuntimeException();
   $b=json_decode((string)file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
   if(!is_array($b))throw new \RuntimeException();
   $this->config->apply((string)$i->getArgument('action'),$b);
   $o->writeln('C Payers configuration recorded.');return Command::SUCCESS;
  }catch(\Throwable){$o->writeln('C Payers configuration rejected or unavailable.');return Command::FAILURE;}
 }
}
