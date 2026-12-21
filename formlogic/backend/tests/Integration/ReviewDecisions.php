<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\ReviewJournal;

/** Exercise a real host journal, plus fresh reads from the two disposable guests. */
trait ReviewDecisions
{
    private function decisions(object $reader,string $route,array $context,array $expected): void
    {
        $journal=new ReviewJournal($this->db);
        $snapshot=$context+['link'=>bin2hex(random_bytes(16)),'grant_revision'=>1,'committed_at'=>time()-10,
            'effect'=>'review:'.$route,'replicated'=>false,'reason'=>'declined'];
        $snapshot['grants']=[...$context['grants'],'review','accept','reject','export'];
        $call=function(string $op,?string $digest=null,array $changes=[]) use ($reader,$journal,$snapshot,$route) {
            return $reader->decide($journal,$route,$op,function($actual,$action) use ($snapshot,$route,$changes): array {
                self::assertSame($route,$actual);
                self::assertTrue($this->db->inTransaction());
                return $changes+['actor'=>$action==='propose'?'sender':'receiver']+$snapshot;
            },$digest);
        };
        $proposed=$call('propose');
        self::assertSame('pending',$proposed['status']);
        self::assertSame($proposed,$call('propose'));
        $this->denied('not_permitted',fn()=>$call('review',null,['actor'=>'outsider']));
        $this->denied('not_permitted',fn()=>$call('review',null,['grants_current'=>false]));
        $preview=$call('review');
        self::assertSame($expected,$preview['fields']);
        $digest=$preview['digest'];
        $this->denied('preview_changed',fn()=>$call('accept',str_repeat('0',64)));
        $this->denied('operation_not_permitted',fn()=>$call('apply',$digest));
        self::assertSame('accepted',$call('accept',$digest)['status']);
        $this->denied('already_reviewed',fn()=>$call('reject',$digest));
        $this->denied('not_permitted',fn()=>$call('export',null,['active'=>false]));
        self::assertSame(['id'=>$proposed['id'],'status'=>'accepted'],$call('export'));
        $query=$this->db->prepare('SELECT payload_json FROM workspace_events WHERE id=?');
        $query->execute([$proposed['id']]);
        self::assertSame(['route'=>$route,'digest'=>$digest],json_decode($query->fetchColumn(),true,8,JSON_THROW_ON_ERROR));
        self::assertFalse($this->db->inTransaction());
    }
}
