<?php
namespace PHPMailer\PHPMailer;
#[\AllowDynamicProperties]
class PHPMailer {
 public static array $calls = [];
 public static bool $accept = true;
 public static bool $throwOnSend = false;
 public string $ErrorInfo = 'Fixture SMTP failure';
 private array $envelope = ['to'=>[], 'cc'=>[], 'bcc'=>[]];
 public function __call($name, $args) {
  $key = ['addAddress'=>'to','addCC'=>'cc','addBCC'=>'bcc'][$name] ?? null;
  if ($key) $this->envelope[$key][] = $args[0];
  return true;
 }
 public function getToAddresses() { return array_map(fn($v)=>[$v,''], $this->envelope['to']); }
 public function getCcAddresses() { return array_map(fn($v)=>[$v,''], $this->envelope['cc']); }
 public function getBccAddresses() { return array_map(fn($v)=>[$v,''], $this->envelope['bcc']); }
 public function preSend() { return true; }
 public function postSend() { return $this->send(); }
 public function send() { self::$calls[] = $this->envelope; if (self::$throwOnSend) throw new \RuntimeException('Fixture transport exception'); return self::$accept; }
}
