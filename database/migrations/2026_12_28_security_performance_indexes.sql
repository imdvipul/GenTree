-- Phase 2: Production Security & Performance Indexes (Additive, Safe Migration)

CREATE TABLE IF NOT EXISTS `api_rate_limits` (
  `scope_key` VARCHAR(128) NOT NULL,
  `window_start` INT UNSIGNED NOT NULL,
  `request_count` INT UNSIGNED NOT NULL DEFAULT 1,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`scope_key`),
  INDEX `idx_arl_window` (`window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Missing performance indexes for frequent tree, member, relationship, event, and notification lookups
CREATE INDEX `idx_rel_fam_active_person` ON `relationships` (`family_id`, `is_active`, `person_id`);
CREATE INDEX `idx_rel_fam_active_related` ON `relationships` (`family_id`, `is_active`, `related_person_id`);
CREATE INDEX `idx_rel_person_type_active` ON `relationships` (`person_id`, `relation_type`, `is_active`);

CREATE INDEX `idx_uml_family_member` ON `user_member_links` (`family_id`, `member_id`);
CREATE INDEX `idx_uml_member` ON `user_member_links` (`member_id`);

CREATE INDEX `idx_fmship_fam_user_role` ON `family_memberships` (`family_id`, `user_id`, `role`);

CREATE INDEX `idx_fm_del_fname` ON `family_members` (`iddelete`, `first_name`);
CREATE INDEX `idx_fm_user_del` ON `family_members` (`user_id`, `iddelete`);

CREATE INDEX `idx_le_del_date` ON `life_events` (`iddelete`, `event_date`);
CREATE INDEX `idx_le_member_del` ON `life_events` (`member_id`, `iddelete`);

CREATE INDEX `idx_notif_user_read_created` ON `notifications` (`user_id`, `is_read`, `created_at`);
CREATE INDEX `idx_notif_ref_token` ON `notifications` (`reference_token`(64));
