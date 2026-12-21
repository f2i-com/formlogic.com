<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Constants\AppPermissions;

/** A separate, active member in both installed apps. Only used by isolated specialist tests. */
trait SuiteReviewerFixture
{
    private function assign(string $source,string $destination,bool $edit=true): string
    {
        $id=bin2hex(random_bytes(16));
        $this->db->prepare("INSERT INTO users(id,email,password_hash,name,plan) VALUES(?,?,'x','Suite reviewer','personal')")
            ->execute([$id,$id.'@example.test']);
        foreach ([$source,$destination] as $app) {
            $role=bin2hex(random_bytes(16));
            $this->db->prepare('INSERT INTO app_roles(id,app_id,name,is_system,sort_order) VALUES(?,?,?,0,0)')
                ->execute([$role,$app,'Reviewer '.substr($role,0,8)]);
            $this->db->prepare("INSERT INTO app_users(id,app_id,user_id,role_id,status,joined_at) VALUES(UUID(),?,?,?,'active',NOW())")
                ->execute([$app,$id,$role]);
            $permissions=[AppPermissions::VIEW_ALL_RESPONSES];
            if ($edit) $permissions[]=AppPermissions::EDIT_RESPONSES;
            foreach ($permissions as $permission) {
                $this->db->prepare('INSERT INTO app_role_permissions(id,role_id,form_id,permission) VALUES(UUID(),?,NULL,?)')
                    ->execute([$role,$permission]);
            }
        }
        return $id;
    }
}
