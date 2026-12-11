<?php
namespace Tests\Support;

/** Matching new-table shapes for existing socket-only MySQL TEMPORARY/shared-RAM fixtures. */
final class ManuscriptSchema
{
    public static function sql(): array {return [
        'ppb_manuscript_versions (id BIGINT AUTO_INCREMENT PRIMARY KEY,subject_type VARCHAR(16),subject_id BIGINT,version_no INT,analyst_id BIGINT,kind VARCHAR(16),source VARCHAR(24),request_id CHAR(36) NULL,raw_text LONGTEXT,raw_sha256 CHAR(64),raw_file_path VARCHAR(255) NULL,raw_file_sha256 CHAR(64) NULL,raw_file_ext VARCHAR(8) NULL,raw_file_name VARCHAR(120) NULL,raw_file_bytes INT NULL,adjusted_text LONGTEXT NULL,render_html LONGTEXT NULL,published_html LONGTEXT NULL,published_wp_id BIGINT NULL,published_at DATETIME NULL,created_at DATETIME,UNIQUE(subject_type,subject_id,version_no))',
        'ppb_manuscript_drafts (id BIGINT AUTO_INCREMENT PRIMARY KEY,assignment_id BIGINT,analyst_id BIGINT,recommend_pick TEXT NULL,body LONGTEXT NULL,base_revision CHAR(64),draft_seq BIGINT,created_at DATETIME,updated_at DATETIME,UNIQUE(assignment_id,analyst_id))',
        'ppb_standalone_posts (id BIGINT AUTO_INCREMENT PRIMARY KEY,submitted_analyst_id BIGINT,author_analyst_id BIGINT,category_id INT,template_id INT,title VARCHAR(255),status VARCHAR(16),request_id CHAR(36),content_sha256 CHAR(64),wp_site VARCHAR(120),wp_post_id BIGINT,wp_request_id CHAR(36),wp_url VARCHAR(500),created_at DATETIME,updated_at DATETIME,UNIQUE(submitted_analyst_id,request_id))',
        'ppb_game_expert_publications (id BIGINT AUTO_INCREMENT PRIMARY KEY,game_id BIGINT NOT NULL UNIQUE,wp_site VARCHAR(120) NOT NULL,wp_expert_id BIGINT NULL,wp_request_id CHAR(36) NULL,status VARCHAR(16) DEFAULT \'pending\',payload_sha256 CHAR(64) NULL,created_at DATETIME,updated_at DATETIME,UNIQUE(wp_site,wp_expert_id))',
        'ppb_expert_publications (id BIGINT AUTO_INCREMENT PRIMARY KEY,assignment_id BIGINT UNIQUE,wp_site VARCHAR(120),wp_expert_id BIGINT NULL,wp_request_id CHAR(36) NULL,status VARCHAR(16),payload_sha256 CHAR(64),created_at DATETIME,updated_at DATETIME,UNIQUE(wp_site,wp_expert_id))',
    ];}
    public static function temporary(): void {foreach(self::sql()as$sql)\Illuminate\Support\Facades\DB::statement('CREATE TEMPORARY TABLE '.$sql.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');}
}
