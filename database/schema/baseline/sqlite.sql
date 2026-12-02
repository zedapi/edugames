PRAGMA foreign_keys=OFF;

CREATE TABLE "admin_audit_logs" ("id" integer primary key autoincrement not null, "actor_user_id" integer, "target_user_id" integer, "action" varchar not null, "summary" varchar, "before" text, "after" text, "context" text, "created_at" datetime, "updated_at" datetime, foreign key("actor_user_id") references "users"("id") on delete set null, foreign key("target_user_id") references "users"("id") on delete set null);

CREATE TABLE "app_settings" ("id" integer primary key autoincrement not null, "group" varchar not null, "key" varchar not null, "type" varchar not null, "value" text, "updated_by_id" integer, "created_at" datetime, "updated_at" datetime, foreign key("updated_by_id") references "users"("id") on delete set null);

CREATE TABLE "auth_verification_codes"(
  "id" integer primary key autoincrement not null,
  "user_id" integer,
  "email" varchar not null,
  "purpose" varchar not null,
  "code_hash" varchar not null,
  "attempts" integer not null default '0',
  "expires_at" datetime not null,
  "consumed_at" datetime,
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("user_id") references "users"("id") on delete cascade
);

CREATE TABLE "baraban_rosters"(
  "id" integer primary key autoincrement not null,
  "uuid" varchar not null,
  "user_id" integer not null,
  "name" varchar not null,
  "student_count" integer not null default '0',
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("user_id") references "users"("id") on delete cascade
);

CREATE TABLE "baraban_students"(
  "id" integer primary key autoincrement not null,
  "roster_id" integer not null,
  "name" varchar not null,
  "sort_order" integer not null default '0',
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("roster_id") references "baraban_rosters"("id") on delete cascade
);

CREATE TABLE "blog_categories"(
  "id" integer primary key autoincrement not null,
  "public_id" varchar not null,
  "created_by_id" integer,
  "locale" varchar not null,
  "title" varchar not null,
  "slug" varchar not null,
  "description" text,
  "image_media_id" integer,
  "sort_order" integer not null default '0',
  "is_active" tinyint(1) not null default '1',
  "created_at" datetime,
  "updated_at" datetime,
  "deleted_at" datetime,
  "translation_key" varchar,
  foreign key("created_by_id") references "users"("id") on delete set null,
  foreign key("image_media_id") references "media_assets"("id") on delete set null
);

CREATE TABLE "blog_post_views"(
  "id" integer primary key autoincrement not null,
  "blog_post_id" integer not null,
  "session_id" varchar,
  "ip_hash" varchar,
  "user_agent_hash" varchar,
  "viewed_at" datetime not null default CURRENT_TIMESTAMP,
  foreign key("blog_post_id") references "blog_posts"("id") on delete cascade
);

CREATE TABLE "blog_posts"(
  "id" integer primary key autoincrement not null,
  "public_id" varchar not null,
  "author_id" integer not null,
  "category_id" integer,
  "locale" varchar not null,
  "title" varchar not null,
  "slug" varchar not null,
  "excerpt" text,
  "content" text not null,
  "cover_image_media_id" integer,
  "views_count" integer not null default '0',
  "is_featured" tinyint(1) not null default '0',
  "is_published" tinyint(1) not null default '0',
  "published_at" datetime,
  "meta_title" varchar,
  "meta_description" text,
  "reading_time_minutes" integer not null default '1',
  "created_at" datetime,
  "updated_at" datetime,
  "deleted_at" datetime,
  "translation_key" varchar,
  foreign key("author_id") references "users"("id") on delete cascade,
  foreign key("category_id") references "blog_categories"("id") on delete set null,
  foreign key("cover_image_media_id") references "media_assets"("id") on delete set null
);

CREATE TABLE "cache"(
  "key" varchar not null,
  "value" text not null,
  "expiration" integer not null,
  primary key("key")
);

CREATE TABLE "cache_locks"(
  "key" varchar not null,
  "owner" varchar not null,
  "expiration" integer not null,
  primary key("key")
);

CREATE TABLE "content_item_options"(
  "id" integer primary key autoincrement not null,
  "item_id" integer not null,
  "media_id" integer,
  "text" text,
  "is_correct" tinyint(1) not null default '0',
  "sort_order" integer not null default '0',
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("item_id") references "content_items"("id") on delete cascade,
  foreign key("media_id") references "media_assets"("id") on delete set null
);

CREATE TABLE "content_items"(
  "id" integer primary key autoincrement not null,
  "set_id" integer not null,
  "media_id" integer,
  "type" varchar not null default 'question',
  "prompt" text not null,
  "language" varchar,
  "answer_payload" text,
  "sort_order" integer not null default '0',
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("set_id") references "content_sets"("id") on delete cascade,
  foreign key("media_id") references "media_assets"("id") on delete set null
);

CREATE TABLE "content_sets"(
  "id" integer primary key autoincrement not null,
  "public_id" varchar not null,
  "owner_id" integer not null,
  "subject_id" integer,
  "topic_id" integer,
  "type" varchar not null,
  "title" varchar not null,
  "slug" varchar,
  "description" text,
  "language" varchar,
  "visibility" varchar not null default('private'),
  "status" varchar not null default('draft'),
  "config" text,
  "items_count" integer not null default('0'),
  "created_at" datetime,
  "updated_at" datetime,
  "deleted_at" datetime,
  "uuid" varchar,
  "grade_id" integer,
  "cover_media_id" integer,
  "plays_count" integer not null default '0',
  foreign key("topic_id") references education_topics("id") on delete set null on update no action,
  foreign key("subject_id") references education_subjects("id") on delete set null on update no action,
  foreign key("owner_id") references users("id") on delete cascade on update no action,
  foreign key("cover_media_id") references "media_assets"("id") on delete set null
);

CREATE TABLE "countries"(
  "id" integer primary key autoincrement not null,
  "code" varchar not null,
  "name" varchar not null,
  "created_at" datetime,
  "updated_at" datetime
);

CREATE TABLE "daily_game_stats"(
  "id" integer primary key autoincrement not null,
  "game_context" varchar not null,
  "game_key" varchar not null,
  "subject_key" varchar not null default '',
  "content_set_id" integer,
  "stat_date" date not null,
  "plays_count" integer not null default '0',
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("content_set_id") references "content_sets"("id") on delete set null
);

CREATE TABLE "daily_user_activity_stats"(
  "id" integer primary key autoincrement not null,
  "stat_date" date not null,
  "actor_key" varchar not null,
  "user_id" integer,
  "event_key" varchar not null,
  "context_key" varchar not null default '',
  "total_count" integer not null default '0',
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("user_id") references "users"("id") on delete set null
);

CREATE TABLE "education_grades"(
  "id" integer primary key autoincrement not null,
  "name" varchar not null,
  "sort_order" integer not null default '0',
  "created_at" datetime,
  "updated_at" datetime,
  "source_uuid" varchar,
  "number" integer,
  "code" varchar,
  "name_ru" varchar,
  "is_active" tinyint(1) not null default '1'
);

CREATE TABLE "education_subject_levels"(
  "id" integer primary key autoincrement not null,
  "subject_id" integer not null,
  "grade_id" integer not null,
  "grade_number" integer not null,
  "hours_per_week" integer not null default '0',
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("subject_id") references "education_subjects"("id") on delete cascade,
  foreign key("grade_id") references "education_grades"("id") on delete cascade
);

CREATE TABLE "education_subjects"(
  "id" integer primary key autoincrement not null,
  "grade_id" integer,
  "name" varchar not null,
  "slug" varchar not null,
  "sort_order" integer not null default '0',
  "created_at" datetime,
  "updated_at" datetime,
  "source_uuid" varchar,
  "code" varchar,
  "category" varchar,
  "name_ru" varchar,
  "name_en" varchar,
  "description_uz" text,
  "description_ru" text,
  "icon" varchar,
  "color" varchar,
  "is_active" tinyint(1) not null default '1',
  foreign key("grade_id") references "education_grades"("id") on delete set null
);

CREATE TABLE "education_topics"(
  "id" integer primary key autoincrement not null,
  "subject_id" integer not null,
  "name" varchar not null,
  "slug" varchar not null,
  "sort_order" integer not null default('0'),
  "created_at" datetime,
  "updated_at" datetime,
  "source_uuid" varchar,
  "grade_id" integer,
  "grade_number" integer,
  "quarter" integer,
  "week" integer,
  "name_ru" varchar,
  "is_active" tinyint(1) not null default '1',
  foreign key("subject_id") references education_subjects("id") on delete cascade on update no action,
  foreign key("grade_id") references "education_grades"("id") on delete set null
);

CREATE TABLE "education_user_topics"(
  "id" integer primary key autoincrement not null,
  "user_id" integer not null,
  "subject_id" integer not null,
  "grade_id" integer not null,
  "grade_number" integer,
  "quarter" integer,
  "week" integer,
  "name" varchar not null,
  "name_ru" varchar,
  "slug" varchar not null,
  "is_active" tinyint(1) not null default '1',
  "sort_order" integer not null default '0',
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("user_id") references "users"("id") on delete cascade,
  foreign key("subject_id") references "education_subjects"("id") on delete cascade,
  foreign key("grade_id") references "education_grades"("id") on delete cascade
);

CREATE TABLE "failed_jobs"(
  "id" integer primary key autoincrement not null,
  "uuid" varchar not null,
  "connection" text not null,
  "queue" text not null,
  "payload" text not null,
  "exception" text not null,
  "failed_at" datetime not null default CURRENT_TIMESTAMP
);

CREATE TABLE "feature_usages"(
  "id" integer primary key autoincrement not null,
  "user_id" integer not null,
  "subscription_id" integer not null,
  "feature_key" varchar not null,
  "period_starts_at" datetime not null,
  "period_ends_at" datetime not null,
  "used_count" integer not null default '0',
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("user_id") references "users"("id") on delete cascade,
  foreign key("subscription_id") references "subscriptions"("id") on delete cascade
);

CREATE TABLE "free_game_rankings"(
  "id" integer primary key autoincrement not null,
  "game_slug" varchar not null,
  "user_id" integer,
  "identity_key" varchar not null,
  "username" varchar not null,
  "level" integer not null,
  "score" integer not null,
  "duration_seconds" integer not null,
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("user_id") references "users"("id") on delete set null
);

CREATE TABLE "game_builder_drafts"(
  "id" integer primary key autoincrement not null,
  "user_id" integer not null,
  "content_set_id" integer,
  "game_key" varchar not null,
  "draft_key" varchar not null,
  "payload" text not null,
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("user_id") references "users"("id") on delete cascade,
  foreign key("content_set_id") references "content_sets"("id") on delete set null
);

CREATE TABLE "job_batches"(
  "id" varchar not null,
  "name" varchar not null,
  "total_jobs" integer not null,
  "pending_jobs" integer not null,
  "failed_jobs" integer not null,
  "failed_job_ids" text not null,
  "options" text,
  "cancelled_at" integer,
  "created_at" integer not null,
  "finished_at" integer,
  primary key("id")
);

CREATE TABLE "jobs"(
  "id" integer primary key autoincrement not null,
  "queue" varchar not null,
  "payload" text not null,
  "attempts" integer not null,
  "reserved_at" integer,
  "available_at" integer not null,
  "created_at" integer not null
);

CREATE TABLE "login_events"(
  "id" integer primary key autoincrement not null,
  "user_id" integer,
  "email" varchar,
  "ip_hash" varchar,
  "user_agent_hash" varchar,
  "successful" tinyint(1) not null default '0',
  "failure_reason" varchar,
  "created_at" datetime not null default CURRENT_TIMESTAMP,
  foreign key("user_id") references "users"("id") on delete set null
);

CREATE TABLE "media_assets"(
  "id" integer primary key autoincrement not null,
  "user_id" integer,
  "disk" varchar not null default 'local',
  "path" varchar not null,
  "original_name" varchar,
  "mime_type" varchar not null,
  "size_bytes" integer not null default '0',
  "kind" varchar not null default 'file',
  "metadata" text,
  "created_at" datetime,
  "updated_at" datetime,
  "deleted_at" datetime,
  "uuid" varchar,
  foreign key("user_id") references "users"("id") on delete set null
);

CREATE TABLE "model_has_permissions"(
  "permission_id" integer not null,
  "model_type" varchar not null,
  "model_id" integer not null,
  foreign key("permission_id") references "permissions"("id") on delete cascade,
  primary key("permission_id", "model_id", "model_type")
);

CREATE TABLE "model_has_roles"(
  "role_id" integer not null,
  "model_type" varchar not null,
  "model_id" integer not null,
  foreign key("role_id") references "roles"("id") on delete cascade,
  primary key("role_id", "model_id", "model_type")
);

CREATE TABLE "notification_recipients"(
  "id" integer primary key autoincrement not null,
  "notification_id" integer not null,
  "user_id" integer not null,
  "read_at" datetime,
  "is_delete" tinyint(1) not null default('0'),
  "created_at" datetime not null default(CURRENT_TIMESTAMP),
  "group_key" varchar,
  "ticket_id" integer,
  "last_message_id" integer,
  "unread_count" integer not null default '1',
  "updated_at" datetime,
  foreign key("user_id") references users("id") on delete cascade on update no action,
  foreign key("notification_id") references notifications("id") on delete cascade on update no action,
  foreign key("ticket_id") references "support_tickets"("id") on delete set null,
  foreign key("last_message_id") references "support_messages"("id") on delete set null
);

CREATE TABLE "notifications"(
  "id" integer primary key autoincrement not null,
  "uuid" varchar,
  "sender_type" varchar,
  "sender_id" integer,
  "type" varchar not null default 'info',
  "title" varchar not null,
  "message" text,
  "message_key" varchar,
  "params" text,
  "link" varchar,
  "is_broadcast" tinyint(1) not null default '0',
  "created_at" datetime not null default CURRENT_TIMESTAMP
);

CREATE TABLE "online_game_results"(
  "id" integer primary key autoincrement not null,
  "room_code" varchar not null,
  "subject_id" integer not null default '0',
  "subject_name" varchar not null,
  "host_user_id" integer,
  "guest_user_id" integer,
  "host_identity" varchar not null default '',
  "guest_identity" varchar not null default '',
  "host_name" varchar not null,
  "guest_name" varchar not null,
  "host_score" integer not null default '0',
  "guest_score" integer not null default '0',
  "winner" varchar not null,
  "finish_reason" varchar not null,
  "rope_position" numeric not null default '0',
  "rope_limit" numeric not null default '0',
  "time_limit_sec" integer not null default '0',
  "remaining_sec" integer not null default '0',
  "started_at" datetime,
  "ended_at" datetime not null,
  "duration_ms" integer not null default '0',
  "created_at" datetime not null default CURRENT_TIMESTAMP,
  foreign key("host_user_id") references "users"("id") on delete set null,
  foreign key("guest_user_id") references "users"("id") on delete set null
);

CREATE TABLE "online_game_rooms"(
  "id" integer primary key autoincrement not null,
  "room_code" varchar not null,
  "mode" varchar not null default 'private',
  "subject_id" integer not null default '0',
  "subject_name" varchar not null,
  "host_user_id" integer,
  "guest_user_id" integer,
  "host_identity" varchar not null default '',
  "guest_identity" varchar not null default '',
  "host_name" varchar not null,
  "guest_name" varchar not null default 'Foydalanuvchi',
  "status" varchar not null default 'waiting',
  "winner" varchar,
  "finish_reason" varchar,
  "time_limit_sec" integer not null default '0',
  "joined_at" datetime,
  "started_at" datetime,
  "ended_at" datetime,
  "last_activity_at" datetime,
  "matches_played" integer not null default '0',
  "created_at" datetime not null default CURRENT_TIMESTAMP,
  foreign key("host_user_id") references "users"("id") on delete set null,
  foreign key("guest_user_id") references "users"("id") on delete set null
);

CREATE TABLE "online_quiz_answers"(
  "id" integer primary key autoincrement not null,
  "room_id" integer not null,
  "participant_id" varchar not null,
  "question_id" integer not null,
  "question_index" integer not null default '0',
  "selected_option" integer not null default '0',
  "is_correct" tinyint(1) not null default '0',
  "response_ms" integer not null default '0',
  "score_awarded" integer not null default '0',
  "answered_at" datetime,
  "created_at" datetime not null default CURRENT_TIMESTAMP,
  "answer_source" varchar not null default 'player'
);

CREATE TABLE "online_quiz_questions"(
  "id" integer primary key autoincrement not null,
  "subject_id" integer not null,
  "question_text" text not null,
  "option_a" varchar not null,
  "option_b" varchar not null,
  "option_c" varchar not null,
  "option_d" varchar not null,
  "correct_option" integer not null default '0',
  "time_limit_sec" integer not null default '20',
  "points" integer not null default '1000',
  "sort_order" integer not null default '0',
  "created_at" datetime not null default CURRENT_TIMESTAMP,
  "updated_at" datetime not null default CURRENT_TIMESTAMP,
  "image_media_id" integer
);

CREATE TABLE "online_quiz_room_players"(
  "id" integer primary key autoincrement not null,
  "room_id" integer not null,
  "participant_id" varchar not null,
  "user_id" integer,
  "nickname" varchar not null,
  "avatar_code" varchar not null,
  "is_host" tinyint(1) not null default '0',
  "score" integer not null default '0',
  "correct_count" integer not null default '0',
  "answer_count" integer not null default '0',
  "total_response_ms" integer not null default '0',
  "avg_response_ms" integer not null default '0',
  "rank_position" integer not null default '0',
  "joined_at" datetime,
  "left_at" datetime,
  "created_at" datetime not null default CURRENT_TIMESTAMP,
  "updated_at" datetime not null default CURRENT_TIMESTAMP
);

CREATE TABLE "online_quiz_room_question_stats"(
  "id" integer primary key autoincrement not null,
  "room_id" integer not null,
  "question_id" integer not null,
  "question_index" integer not null default '0',
  "question_text_snapshot" text not null,
  "question_options_snapshot" text,
  "correct_option" integer not null default '0',
  "total_players" integer not null default '0',
  "answered_count" integer not null default '0',
  "correct_count" integer not null default '0',
  "incorrect_count" integer not null default '0',
  "timeout_count" integer not null default '0',
  "average_response_ms" integer not null default '0',
  "fastest_response_ms" integer not null default '0',
  "slowest_response_ms" integer not null default '0',
  "correct_rate" numeric not null default '0',
  "media_used" tinyint(1) not null default '0',
  "option_counts" text,
  "created_at" datetime not null default CURRENT_TIMESTAMP,
  "updated_at" datetime not null default CURRENT_TIMESTAMP
);

CREATE TABLE "online_quiz_rooms"(
  "id" integer primary key autoincrement not null,
  "room_pin" varchar not null,
  "subject_id" integer not null,
  "subject_name" varchar not null,
  "host_user_id" integer,
  "host_name" varchar not null,
  "status" varchar not null default 'waiting',
  "total_questions" integer not null default '0',
  "started_at" datetime,
  "ended_at" datetime,
  "created_at" datetime not null default CURRENT_TIMESTAMP,
  "updated_at" datetime not null default CURRENT_TIMESTAMP,
  "settings_snapshot" text
);

CREATE TABLE "online_quiz_subjects"(
  "id" integer primary key autoincrement not null,
  "user_id" integer not null,
  "name" varchar not null,
  "slug" varchar not null,
  "description" text,
  "is_active" tinyint(1) not null default '1',
  "created_at" datetime not null default CURRENT_TIMESTAMP,
  "updated_at" datetime not null default CURRENT_TIMESTAMP,
  "grade_id" integer,
  "subject_id" integer,
  "cover_media_id" integer,
  "language" varchar not null default 'uz',
  "visibility" varchar not null default 'public',
  "config" text
);

CREATE TABLE "password_reset_tokens"(
  "email" varchar not null,
  "token" varchar not null,
  "created_at" datetime,
  primary key("email")
);

CREATE TABLE "payment_intents" ("id" integer primary key autoincrement not null, "public_id" varchar not null, "user_id" integer not null, "plan_id" integer, "provider_id" integer, "currency" varchar not null default ('UZS'), "status" varchar not null default ('pending'), "metadata" text, "expires_at" datetime, "confirmed_at" datetime, "created_at" datetime, "updated_at" datetime, "client_ip" varchar, "geoip_context" text, "amount_minor" integer not null, "subscription_id" integer, foreign key("user_id") references users("id") on delete restrict on update no action, foreign key("provider_id") references payment_providers("id") on delete set null on update no action, foreign key("plan_id") references plans("id") on delete set null on update no action, foreign key("subscription_id") references "subscriptions"("id") on delete restrict);

CREATE TABLE "payment_providers"(
  "id" integer primary key autoincrement not null,
  "code" varchar not null,
  "name" varchar not null,
  "is_active" tinyint(1) not null default '1',
  "config" text,
  "created_at" datetime,
  "updated_at" datetime
);

CREATE TABLE "payment_receipts" ("id" integer primary key autoincrement not null, "uuid" varchar not null, "payment_id" integer not null, "user_id" integer not null, "locale" varchar not null default ('uz'), "disk" varchar not null default ('local'), "path" varchar not null, "data" text, "generated_at" datetime, "created_at" datetime, "updated_at" datetime, foreign key("user_id") references users("id") on delete restrict on update no action, foreign key("payment_id") references "payments"("id") on delete restrict);

CREATE TABLE "payment_transactions"(
  "id" integer primary key autoincrement not null,
  "payment_id" integer,
  "provider_id" integer not null,
  "external_id" varchar,
  "status" varchar not null default 'pending',
  "payload" text,
  "created_at" datetime,
  "updated_at" datetime, "type" varchar not null default 'charge', "idempotency_key" varchar, "amount_minor" integer,
  foreign key("payment_id") references "payments"("id") on delete set null,
  foreign key("provider_id") references "payment_providers"("id")
);

CREATE TABLE "payments" ("id" integer primary key autoincrement not null, "public_id" varchar not null, "user_id" integer not null, "plan_id" integer, "payment_intent_id" integer, "provider_id" integer, "currency" varchar not null default ('UZS'), "status" varchar not null default ('pending'), "external_transaction_id" varchar, "note" text, "created_at" datetime, "updated_at" datetime, "client_ip" varchar, "geoip_context" text, "amount_minor" integer not null, "subscription_id" integer, foreign key("user_id") references users("id") on delete restrict on update no action, foreign key("provider_id") references payment_providers("id") on delete set null on update no action, foreign key("payment_intent_id") references payment_intents("id") on delete set null on update no action, foreign key("plan_id") references plans("id") on delete set null on update no action, foreign key("subscription_id") references "subscriptions"("id") on delete restrict);

CREATE TABLE "permissions"(
  "id" integer primary key autoincrement not null,
  "name" varchar not null,
  "guard_name" varchar not null,
  "created_at" datetime,
  "updated_at" datetime
);

CREATE TABLE "plan_features"(
  "id" integer primary key autoincrement not null,
  "plan_id" integer not null,
  "feature_key" varchar not null,
  "limit_value" integer,
  "unlimited" tinyint(1) not null default '0',
  "period" varchar not null default 'subscription',
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("plan_id") references "plans"("id") on delete cascade
);

CREATE TABLE "plans"(
  "id" integer primary key autoincrement not null,
  "code" varchar not null,
  "name" varchar not null,
  "description" text,
  "currency" varchar not null default 'UZS',
  "billing_period" varchar not null default 'month',
  "duration_months" integer not null default '1',
  "is_public" tinyint(1) not null default '1',
  "is_active" tinyint(1) not null default '1',
  "is_recommended" tinyint(1) not null default '0',
  "sort_order" integer not null default '0',
  "created_at" datetime,
  "updated_at" datetime
, "price_minor" integer not null default '0');

CREATE TABLE "profiles"(
  "id" integer primary key autoincrement not null,
  "user_id" integer not null,
  "avatar_media_id" integer,
  "country_id" integer,
  "display_name" varchar,
  "bio" text,
  "avatar_crop" text,
  "created_at" datetime,
  "updated_at" datetime,
  "deleted_at" datetime,
  foreign key("user_id") references "users"("id") on delete cascade,
  foreign key("avatar_media_id") references "media_assets"("id") on delete set null,
  foreign key("country_id") references "countries"("id") on delete set null
);

CREATE TABLE "promo_code_plan"(
  "promo_code_id" integer not null,
  "plan_id" integer not null,
  foreign key("promo_code_id") references "promo_codes"("id") on delete cascade,
  foreign key("plan_id") references "plans"("id") on delete cascade,
  primary key("promo_code_id", "plan_id")
);

CREATE TABLE "promo_code_redemptions"(
  "id" integer primary key autoincrement not null,
  "promo_code_id" integer not null,
  "user_id" integer not null,
  "plan_id" integer,
  "payment_intent_id" integer,
  "payment_id" integer,
  "code" varchar not null,
  "redeemed_at" datetime not null default CURRENT_TIMESTAMP,
  "created_at" datetime,
  "updated_at" datetime, "amount_before_minor" integer not null, "discount_amount_minor" integer not null, "amount_after_minor" integer not null,
  foreign key("promo_code_id") references "promo_codes"("id") on delete cascade,
  foreign key("user_id") references "users"("id") on delete cascade,
  foreign key("plan_id") references "plans"("id") on delete set null,
  foreign key("payment_intent_id") references "payment_intents"("id") on delete set null,
  foreign key("payment_id") references "payments"("id") on delete set null
);

CREATE TABLE "promo_codes"(
  "id" integer primary key autoincrement not null,
  "code" varchar not null,
  "type" varchar not null default 'percent',
  "currency" varchar not null default 'UZS',
  "max_uses" integer,
  "per_user_limit" integer not null default '1',
  "uses_count" integer not null default '0',
  "starts_at" datetime,
  "ends_at" datetime,
  "is_active" tinyint(1) not null default '1',
  "created_at" datetime,
  "updated_at" datetime
, "value_minor" integer not null default '0');

CREATE TABLE "role_has_permissions"(
  "permission_id" integer not null,
  "role_id" integer not null,
  foreign key("permission_id") references "permissions"("id") on delete cascade,
  foreign key("role_id") references "roles"("id") on delete cascade,
  primary key("permission_id", "role_id")
);

CREATE TABLE "roles"(
  "id" integer primary key autoincrement not null,
  "name" varchar not null,
  "guard_name" varchar not null,
  "created_at" datetime,
  "updated_at" datetime
);

CREATE TABLE "saved_item_share_links"(
  "id" integer primary key autoincrement not null,
  "uuid" varchar not null,
  "saved_item_id" integer not null,
  "user_id" integer not null,
  "token" text not null,
  "token_hash" varchar not null,
  "expires_at" datetime,
  "revoked_at" datetime,
  "last_accessed_at" datetime,
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("saved_item_id") references "saved_items"("id") on delete cascade,
  foreign key("user_id") references "users"("id") on delete cascade
);

CREATE TABLE "saved_items"(
  "id" integer primary key autoincrement not null,
  "user_id" integer not null,
  "item_type" varchar not null,
  "title" varchar not null,
  "payload" text not null,
  "metadata" text,
  "created_at" datetime,
  "updated_at" datetime,
  "uuid" varchar,
  "visibility" varchar not null default 'private',
  "status" varchar not null default 'draft',
  "folder" varchar,
  "tags" text,
  "subject_name" varchar,
  "grade_label" varchar,
  "language" varchar,
  "views_count" integer not null default '0',
  "last_opened_at" datetime,
  "published_at" datetime,
  "archived_at" datetime,
  "deleted_at" datetime,
  foreign key("user_id") references "users"("id") on delete cascade
);

CREATE TABLE "search_documents"(
  "id" integer primary key autoincrement not null,
  "document_key" varchar not null,
  "searchable_type" varchar not null,
  "searchable_id" integer,
  "owner_id" integer,
  "locale" varchar,
  "category" varchar not null,
  "visibility" varchar not null default 'public',
  "status" varchar not null default 'active',
  "title" varchar not null,
  "description" text,
  "keywords" text,
  "url" varchar not null,
  "icon" varchar,
  "weight" integer not null default '100',
  "popularity" integer not null default '0',
  "published_at" datetime,
  "source_updated_at" datetime,
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("owner_id") references "users"("id") on delete set null
);

CREATE TABLE "sessions"(
  "id" varchar not null,
  "user_id" integer,
  "ip_address" varchar,
  "user_agent" text,
  "payload" text not null,
  "last_activity" integer not null,
  primary key("id")
);

CREATE TABLE "social_accounts"(
  "id" integer primary key autoincrement not null,
  "user_id" integer not null,
  "provider" varchar not null,
  "provider_id" varchar not null,
  "email" varchar,
  "profile" text,
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("user_id") references "users"("id") on delete cascade
);

CREATE TABLE "subscriptions" ("id" integer primary key autoincrement not null, "user_id" integer not null, "plan_id" integer not null, "status" varchar not null default ('active'), "source" varchar not null default ('payment'), "granted_by_admin_id" integer, "current_period_starts_at" datetime, "current_period_ends_at" datetime, "starts_at" datetime, "ends_at" datetime, "cancelled_at" datetime, "created_at" datetime, "updated_at" datetime, "cancel_at_period_end" tinyint(1) not null default '0', "cancel_requested_at" datetime, "cancellation_reason" varchar, foreign key("plan_id") references plans("id") on delete no action on update no action, foreign key("granted_by_admin_id") references users("id") on delete set null on update no action, foreign key("user_id") references "users"("id") on delete restrict);

CREATE TABLE "support_assignments"(
  "id" integer primary key autoincrement not null,
  "ticket_id" integer not null,
  "actor_id" integer,
  "previous_admin_id" integer,
  "assigned_admin_id" integer,
  "created_at" datetime not null default CURRENT_TIMESTAMP,
  foreign key("ticket_id") references "support_tickets"("id") on delete cascade,
  foreign key("actor_id") references "users"("id") on delete set null,
  foreign key("previous_admin_id") references "users"("id") on delete set null,
  foreign key("assigned_admin_id") references "users"("id") on delete set null
);

CREATE TABLE "support_attachments"(
  "id" integer primary key autoincrement not null,
  "message_id" integer not null,
  "media_id" integer not null,
  "created_at" datetime,
  "updated_at" datetime,
  "uuid" varchar,
  foreign key("message_id") references "support_messages"("id") on delete cascade,
  foreign key("media_id") references "media_assets"("id") on delete cascade
);

CREATE TABLE "support_canned_replies"(
  "id" integer primary key autoincrement not null,
  "title" varchar not null,
  "body" text not null,
  "is_active" tinyint(1) not null default '1',
  "created_by_id" integer,
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("created_by_id") references "users"("id") on delete set null
);

CREATE TABLE "support_feedback"(
  "id" integer primary key autoincrement not null,
  "ticket_id" integer not null,
  "user_id" integer not null,
  "rating" integer not null,
  "comment" text,
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("ticket_id") references "support_tickets"("id") on delete cascade,
  foreign key("user_id") references "users"("id") on delete cascade
);

CREATE TABLE "support_messages"(
  "id" integer primary key autoincrement not null,
  "ticket_id" integer not null,
  "sender_id" integer,
  "reply_to_id" integer,
  "sender_role" varchar not null default 'user',
  "message" text not null,
  "created_at" datetime,
  "updated_at" datetime,
  "type" varchar not null default 'message',
  "edited_at" datetime,
  "deleted_at" datetime,
  "deleted_by_id" integer,
  foreign key("ticket_id") references "support_tickets"("id") on delete cascade,
  foreign key("sender_id") references "users"("id") on delete set null,
  foreign key("reply_to_id") references "support_messages"("id") on delete set null
);

CREATE TABLE "support_participants"(
  "id" integer primary key autoincrement not null,
  "ticket_id" integer not null,
  "user_id" integer not null,
  "role" varchar not null default 'user',
  "last_read_message_id" integer,
  "last_read_at" datetime,
  "created_at" datetime,
  "updated_at" datetime,
  "last_seen_at" datetime,
  "last_typing_at" datetime,
  foreign key("ticket_id") references "support_tickets"("id") on delete cascade,
  foreign key("user_id") references "users"("id") on delete cascade,
  foreign key("last_read_message_id") references "support_messages"("id") on delete set null
);

CREATE TABLE "support_status_events"(
  "id" integer primary key autoincrement not null,
  "ticket_id" integer not null,
  "actor_id" integer,
  "from_status" varchar,
  "to_status" varchar not null,
  "created_at" datetime not null default CURRENT_TIMESTAMP,
  foreign key("ticket_id") references "support_tickets"("id") on delete cascade,
  foreign key("actor_id") references "users"("id") on delete set null
);

CREATE TABLE "support_tickets"(
  "id" integer primary key autoincrement not null,
  "public_id" varchar not null,
  "user_id" integer not null,
  "assigned_admin_id" integer,
  "category" varchar not null,
  "subject" varchar not null,
  "status" varchar not null,
  "last_message_at" datetime,
  "closed_at" datetime,
  "created_at" datetime,
  "updated_at" datetime,
  "deleted_at" datetime,
  "number" varchar,
  "locale" varchar,
  "source" varchar not null default('web'),
  "last_user_message_at" datetime,
  "last_staff_message_at" datetime,
  "resolved_at" datetime,
  "closed_by_id" integer,
  "category_key" varchar,
  "status_key" varchar,
  foreign key("assigned_admin_id") references users("id") on delete set null on update no action,
  foreign key("user_id") references users("id") on delete cascade on update no action
);

CREATE TABLE "user_devices"(
  "id" integer primary key autoincrement not null,
  "user_id" integer not null,
  "session_id" varchar,
  "device_name" varchar,
  "user_agent_hash" varchar,
  "ip_hash" varchar,
  "last_used_at" datetime,
  "revoked_at" datetime,
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("user_id") references "users"("id") on delete cascade
);

CREATE TABLE "user_recent_searches"(
  "id" integer primary key autoincrement not null,
  "user_id" integer not null,
  "locale" varchar not null,
  "query" varchar not null,
  "query_hash" varchar not null,
  "last_used_at" datetime not null,
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("user_id") references "users"("id") on delete cascade
);

CREATE TABLE "users"(
  "id" integer primary key autoincrement not null,
  "name" varchar not null,
  "username" varchar,
  "email" varchar not null,
  "email_verified_at" datetime,
  "registered_via" varchar not null default 'email',
  "locale" varchar,
  "last_login_at" datetime,
  "password_changed_at" datetime,
  "is_ban" tinyint(1) not null default '0',
  "is_verified" tinyint(1) not null default '0',
  "password" varchar not null,
  "remember_token" varchar,
  "created_at" datetime,
  "updated_at" datetime
, "deleted_at" datetime);

CREATE TABLE "video_lessons"(
  "id" integer primary key autoincrement not null,
  "public_id" varchar not null,
  "creator_id" integer not null,
  "locale" varchar not null,
  "title" varchar not null,
  "slug" varchar not null,
  "description" text,
  "youtube_url" varchar not null,
  "youtube_id" varchar not null,
  "oembed_title" varchar,
  "oembed_author_name" varchar,
  "oembed_thumbnail_url" varchar,
  "oembed_fetched_at" datetime,
  "sort_order" integer not null default '0',
  "is_published" tinyint(1) not null default '0',
  "published_at" datetime,
  "created_at" datetime,
  "updated_at" datetime,
  "deleted_at" datetime, "translation_key" varchar,
  foreign key("creator_id") references "users"("id") on delete cascade
);

CREATE TABLE "webhook_events"(
  "id" integer primary key autoincrement not null,
  "provider_id" integer not null,
  "external_event_id" varchar,
  "status" varchar not null default 'received',
  "payload" text not null,
  "processed_at" datetime,
  "created_at" datetime,
  "updated_at" datetime,
  foreign key("provider_id") references "payment_providers"("id")
);

CREATE TABLE "withdrawals" ("id" integer primary key autoincrement not null, "public_id" varchar not null, "amount_minor" integer not null, "currency" varchar not null default 'UZS', "status" varchar not null default 'pending', "destination_type" varchar not null default 'bank_card', "destination_label" varchar not null, "reference" varchar, "note" text, "requested_by_id" integer, "reviewed_by_id" integer, "processed_at" datetime, "deleted_by_id" integer, "deleted_reason" text, "deleted_at" datetime, "created_at" datetime, "updated_at" datetime, foreign key("requested_by_id") references "users"("id") on delete set null, foreign key("reviewed_by_id") references "users"("id") on delete set null, foreign key("deleted_by_id") references "users"("id") on delete set null);

CREATE INDEX "admin_audit_logs_action_index" on "admin_audit_logs" ("action");

CREATE INDEX "admin_audit_logs_actor_created_idx" on "admin_audit_logs" ("actor_user_id", "created_at");

CREATE INDEX "admin_audit_logs_target_created_idx" on "admin_audit_logs" ("target_user_id", "created_at");

CREATE UNIQUE INDEX "app_settings_group_key_unique" on "app_settings" ("group", "key");

CREATE INDEX "app_settings_group_updated_idx" on "app_settings" ("group", "updated_at");

CREATE INDEX "auth_verification_codes_email_purpose_consumed_at_index" on "auth_verification_codes"(
  "email",
  "purpose",
  "consumed_at"
);

CREATE INDEX "auth_verification_codes_user_id_purpose_consumed_at_index" on "auth_verification_codes"(
  "user_id",
  "purpose",
  "consumed_at"
);

CREATE UNIQUE INDEX "baraban_rosters_user_id_name_unique" on "baraban_rosters"(
  "user_id",
  "name"
);

CREATE INDEX "baraban_rosters_user_id_updated_at_index" on "baraban_rosters"(
  "user_id",
  "updated_at"
);

CREATE UNIQUE INDEX "baraban_rosters_uuid_unique" on "baraban_rosters"("uuid");

CREATE INDEX "baraban_students_roster_id_sort_order_index" on "baraban_students"(
  "roster_id",
  "sort_order"
);

CREATE INDEX "blog_categories_is_active_index" on "blog_categories"(
  "is_active"
);

CREATE INDEX "blog_categories_locale_index" on "blog_categories"("locale");

CREATE UNIQUE INDEX "blog_categories_locale_slug_unique" on "blog_categories"(
  "locale",
  "slug"
);

CREATE UNIQUE INDEX "blog_categories_public_id_unique" on "blog_categories"(
  "public_id"
);

CREATE INDEX "blog_categories_translation_locale_index" on "blog_categories"(
  "translation_key",
  "locale"
);

CREATE INDEX "blog_post_views_blog_post_id_viewed_at_index" on "blog_post_views"(
  "blog_post_id",
  "viewed_at"
);

CREATE INDEX "blog_post_views_session_id_index" on "blog_post_views"(
  "session_id"
);

CREATE INDEX "blog_posts_is_featured_index" on "blog_posts"("is_featured");

CREATE INDEX "blog_posts_is_published_index" on "blog_posts"("is_published");

CREATE INDEX "blog_posts_locale_index" on "blog_posts"("locale");

CREATE INDEX "blog_posts_locale_is_published_published_at_index" on "blog_posts"(
  "locale",
  "is_published",
  "published_at"
);

CREATE UNIQUE INDEX "blog_posts_locale_slug_unique" on "blog_posts"(
  "locale",
  "slug"
);

CREATE INDEX "blog_posts_popular_listing_idx" on "blog_posts"(
  "locale",
  "is_published",
  "deleted_at",
  "views_count",
  "published_at",
  "id"
);

CREATE UNIQUE INDEX "blog_posts_public_id_unique" on "blog_posts"("public_id");

CREATE INDEX "blog_posts_published_at_index" on "blog_posts"("published_at");

CREATE INDEX "blog_posts_translation_locale_index" on "blog_posts"(
  "translation_key",
  "locale"
);

CREATE INDEX "content_items_language_index" on "content_items"("language");

CREATE INDEX "content_sets_hub_owner_idx" on "content_sets"(
  "owner_id",
  "type",
  "status",
  "updated_at",
  "id"
);

CREATE INDEX "content_sets_hub_public_idx" on "content_sets"(
  "type",
  "status",
  "visibility",
  "updated_at",
  "id"
);

CREATE INDEX "content_sets_language_index" on "content_sets"("language");

CREATE INDEX "content_sets_owner_recent_idx" on "content_sets" ("owner_id", "created_at", "id");

CREATE UNIQUE INDEX "content_sets_public_id_unique" on "content_sets"(
  "public_id"
);

CREATE INDEX "content_sets_slug_index" on "content_sets"("slug");

CREATE INDEX "content_sets_status_index" on "content_sets"("status");

CREATE INDEX "content_sets_type_index" on "content_sets"("type");

CREATE UNIQUE INDEX "content_sets_uuid_unique" on "content_sets"("uuid");

CREATE INDEX "content_sets_visibility_index" on "content_sets"("visibility");

CREATE UNIQUE INDEX "countries_code_unique" on "countries"("code");

CREATE INDEX "daily_game_stats_content_set_date_index" on "daily_game_stats"(
  "content_set_id",
  "stat_date"
);

CREATE INDEX "daily_game_stats_game_context_index" on "daily_game_stats"(
  "game_context"
);

CREATE INDEX "daily_game_stats_game_key_index" on "daily_game_stats"(
  "game_key"
);

CREATE UNIQUE INDEX "daily_game_stats_identity_unique" on "daily_game_stats"(
  "game_context",
  "game_key",
  "subject_key",
  "stat_date"
);

CREATE INDEX "daily_game_stats_stat_date_index" on "daily_game_stats"(
  "stat_date"
);

CREATE INDEX "daily_user_activity_stats_actor_key_index" on "daily_user_activity_stats"(
  "actor_key"
);

CREATE INDEX "daily_user_activity_stats_event_key_index" on "daily_user_activity_stats"(
  "event_key"
);

CREATE UNIQUE INDEX "daily_user_activity_stats_identity_unique" on "daily_user_activity_stats"(
  "stat_date",
  "actor_key",
  "event_key",
  "context_key"
);

CREATE INDEX "daily_user_activity_stats_stat_date_index" on "daily_user_activity_stats"(
  "stat_date"
);

CREATE INDEX "daily_user_activity_user_recent_idx" on "daily_user_activity_stats" ("user_id", "stat_date", "id");

CREATE UNIQUE INDEX "education_grades_code_unique" on "education_grades"(
  "code"
);

CREATE UNIQUE INDEX "education_grades_source_uuid_unique" on "education_grades"(
  "source_uuid"
);

CREATE UNIQUE INDEX "education_subject_levels_subject_grade_unique" on "education_subject_levels"(
  "subject_id",
  "grade_id"
);

CREATE UNIQUE INDEX "education_subjects_code_unique" on "education_subjects"(
  "code"
);

CREATE UNIQUE INDEX "education_subjects_slug_unique" on "education_subjects"(
  "slug"
);

CREATE UNIQUE INDEX "education_subjects_source_uuid_unique" on "education_subjects"(
  "source_uuid"
);

CREATE UNIQUE INDEX "education_topics_source_uuid_unique" on "education_topics"(
  "source_uuid"
);

CREATE UNIQUE INDEX "education_topics_subject_grade_slug_unique" on "education_topics"(
  "subject_id",
  "grade_id",
  "slug"
);

CREATE INDEX "education_topics_subject_id_index" on "education_topics"(
  "subject_id"
);

CREATE INDEX "education_user_topics_user_recent_idx" on "education_user_topics" ("user_id", "id");

CREATE UNIQUE INDEX "education_user_topics_user_subject_grade_slug_unique" on "education_user_topics"(
  "user_id",
  "subject_id",
  "grade_id",
  "slug"
);

CREATE INDEX "education_user_topics_user_subject_grade_sort_index" on "education_user_topics"(
  "user_id",
  "subject_id",
  "grade_id",
  "sort_order"
);

CREATE UNIQUE INDEX "failed_jobs_uuid_unique" on "failed_jobs"("uuid");

CREATE UNIQUE INDEX "feature_usage_period_unique" on "feature_usages"(
  "user_id",
  "subscription_id",
  "feature_key",
  "period_starts_at"
);

CREATE UNIQUE INDEX "free_game_rankings_game_slug_identity_key_unique" on "free_game_rankings"(
  "game_slug",
  "identity_key"
);

CREATE INDEX "free_game_rankings_game_slug_score_duration_seconds_index" on "free_game_rankings"(
  "game_slug",
  "score",
  "duration_seconds"
);

CREATE INDEX "free_game_rankings_game_slug_updated_at_index" on "free_game_rankings"(
  "game_slug",
  "updated_at"
);

CREATE INDEX "game_builder_drafts_game_key_index" on "game_builder_drafts"(
  "game_key"
);

CREATE UNIQUE INDEX "game_builder_drafts_user_id_draft_key_unique" on "game_builder_drafts"(
  "user_id",
  "draft_key"
);

CREATE INDEX "idx_ogr_created" on "online_game_results"("created_at");

CREATE INDEX "idx_ogr_guest_user" on "online_game_results"("guest_user_id");

CREATE INDEX "idx_ogr_host_user" on "online_game_results"("host_user_id");

CREATE INDEX "idx_ogr_subject" on "online_game_results"("subject_id");

CREATE INDEX "idx_ogrm_created" on "online_game_rooms"("created_at");

CREATE INDEX "idx_ogrm_guest_user" on "online_game_rooms"("guest_user_id");

CREATE INDEX "idx_ogrm_host_user" on "online_game_rooms"("host_user_id");

CREATE INDEX "idx_ogrm_last_activity" on "online_game_rooms"(
  "last_activity_at"
);

CREATE INDEX "idx_ogrm_status" on "online_game_rooms"("status");

CREATE INDEX "idx_ogrm_subject" on "online_game_rooms"("subject_id");

CREATE INDEX "idx_online_quiz_answers_participant" on "online_quiz_answers"(
  "participant_id",
  "created_at"
);

CREATE INDEX "idx_online_quiz_answers_question" on "online_quiz_answers"(
  "question_id"
);

CREATE INDEX "idx_online_quiz_answers_room_question" on "online_quiz_answers"(
  "room_id",
  "question_index"
);

CREATE INDEX "idx_online_quiz_answers_room_source" on "online_quiz_answers"(
  "room_id",
  "answer_source"
);

CREATE INDEX "idx_online_quiz_questions_image_media" on "online_quiz_questions"(
  "image_media_id"
);

CREATE INDEX "idx_online_quiz_questions_subject_correct" on "online_quiz_questions"(
  "subject_id",
  "correct_option"
);

CREATE INDEX "idx_online_quiz_questions_subject_order" on "online_quiz_questions"(
  "subject_id",
  "sort_order",
  "id"
);

CREATE INDEX "idx_online_quiz_room_players_room_rank" on "online_quiz_room_players"(
  "room_id",
  "rank_position",
  "score"
);

CREATE INDEX "idx_online_quiz_room_players_user_created" on "online_quiz_room_players"(
  "user_id",
  "created_at"
);

CREATE INDEX "idx_online_quiz_room_question_stats_question_rate" on "online_quiz_room_question_stats"(
  "question_id",
  "correct_rate"
);

CREATE INDEX "idx_online_quiz_room_question_stats_room_rate" on "online_quiz_room_question_stats"(
  "room_id",
  "correct_rate"
);

CREATE INDEX "idx_online_quiz_rooms_host_created" on "online_quiz_rooms"(
  "host_user_id",
  "created_at"
);

CREATE INDEX "idx_online_quiz_rooms_pin_created" on "online_quiz_rooms"(
  "room_pin",
  "created_at"
);

CREATE INDEX "idx_online_quiz_rooms_subject_created" on "online_quiz_rooms"(
  "subject_id",
  "created_at"
);

CREATE INDEX "idx_online_quiz_subjects_cover_media" on "online_quiz_subjects"(
  "cover_media_id"
);

CREATE INDEX "idx_online_quiz_subjects_grade" on "online_quiz_subjects"(
  "grade_id"
);

CREATE INDEX "idx_online_quiz_subjects_language" on "online_quiz_subjects"(
  "language"
);

CREATE INDEX "idx_online_quiz_subjects_subject" on "online_quiz_subjects"(
  "subject_id"
);

CREATE INDEX "idx_online_quiz_subjects_user_active" on "online_quiz_subjects"(
  "user_id",
  "is_active"
);

CREATE INDEX "idx_online_quiz_subjects_user_updated" on "online_quiz_subjects"(
  "user_id",
  "updated_at"
);

CREATE INDEX "idx_online_quiz_subjects_visibility" on "online_quiz_subjects"(
  "visibility"
);

CREATE INDEX "jobs_queue_index" on "jobs"("queue");

CREATE INDEX "login_events_user_id_created_at_index" on "login_events"(
  "user_id",
  "created_at"
);

CREATE INDEX "media_assets_kind_index" on "media_assets"("kind");

CREATE UNIQUE INDEX "media_assets_uuid_unique" on "media_assets"("uuid");

CREATE INDEX "model_has_permissions_model_id_model_type_index" on "model_has_permissions"(
  "model_id",
  "model_type"
);

CREATE INDEX "model_has_roles_model_id_model_type_index" on "model_has_roles"(
  "model_id",
  "model_type"
);

CREATE UNIQUE INDEX "notification_recipients_active_group_unique" on "notification_recipients"(
  "user_id",
  "group_key"
);

CREATE INDEX "notification_recipients_is_delete_index" on "notification_recipients"(
  "is_delete"
);

CREATE UNIQUE INDEX "notification_recipients_notification_id_user_id_unique" on "notification_recipients"(
  "notification_id",
  "user_id"
);

CREATE INDEX "notification_recipients_ticket_read_index" on "notification_recipients"(
  "user_id",
  "ticket_id",
  "read_at"
);

CREATE INDEX "notification_recipients_user_deleted_created_idx" on "notification_recipients"(
  "user_id",
  "is_delete",
  "created_at",
  "id"
);

CREATE INDEX "notification_recipients_user_deleted_read_idx" on "notification_recipients"(
  "user_id",
  "is_delete",
  "read_at"
);

CREATE INDEX "notifications_sender_type_sender_id_index" on "notifications"(
  "sender_type",
  "sender_id"
);

CREATE UNIQUE INDEX "notifications_uuid_unique" on "notifications"("uuid");

CREATE UNIQUE INDEX "online_game_rooms_room_code_unique" on "online_game_rooms"(
  "room_code"
);

CREATE INDEX "online_quiz_subjects_user_recent_idx" on "online_quiz_subjects" ("user_id", "id");

CREATE INDEX "online_quiz_subjects_user_visibility_updated_idx" on "online_quiz_subjects"(
  "user_id",
  "visibility",
  "updated_at",
  "id"
);

CREATE INDEX "online_quiz_subjects_visibility_updated_idx" on "online_quiz_subjects"(
  "visibility",
  "updated_at",
  "id"
);

CREATE INDEX "payment_intents_provider_status_index" on "payment_intents" ("provider_id", "status");

CREATE UNIQUE INDEX "payment_intents_public_id_unique" on "payment_intents" ("public_id");

CREATE INDEX "payment_intents_status_expires_at_index" on "payment_intents" ("status", "expires_at");

CREATE INDEX "payment_intents_status_index" on "payment_intents" ("status");

CREATE UNIQUE INDEX "payment_providers_code_unique" on "payment_providers"(
  "code"
);

CREATE INDEX "payment_receipts_locale_index" on "payment_receipts" ("locale");

CREATE UNIQUE INDEX "payment_receipts_payment_id_locale_unique" on "payment_receipts" ("payment_id", "locale");

CREATE UNIQUE INDEX "payment_receipts_uuid_unique" on "payment_receipts" ("uuid");

CREATE UNIQUE INDEX "payment_transactions_idempotency_key_unique" on "payment_transactions" ("idempotency_key");

CREATE INDEX "payment_transactions_payment_status_index" on "payment_transactions"(
  "payment_id",
  "status"
);

CREATE UNIQUE INDEX "payment_transactions_provider_id_external_id_unique" on "payment_transactions"(
  "provider_id",
  "external_id"
);

CREATE INDEX "payments_client_ip_index" on "payments" ("client_ip");

CREATE INDEX "payments_external_transaction_id_index" on "payments" ("external_transaction_id");

CREATE INDEX "payments_intent_status_index" on "payments" ("payment_intent_id", "status");

CREATE UNIQUE INDEX "payments_public_id_unique" on "payments" ("public_id");

CREATE INDEX "payments_status_index" on "payments" ("status");

CREATE INDEX "payments_user_created_idx" on "payments" ("user_id", "created_at", "id");

CREATE INDEX "payments_user_status_created_at_index" on "payments" ("user_id", "status", "created_at");

CREATE UNIQUE INDEX "permissions_name_guard_name_unique" on "permissions"(
  "name",
  "guard_name"
);

CREATE UNIQUE INDEX "plan_features_plan_id_feature_key_unique" on "plan_features"(
  "plan_id",
  "feature_key"
);

CREATE UNIQUE INDEX "plans_code_unique" on "plans"("code");

CREATE INDEX "plans_sort_order_index" on "plans"("sort_order");

CREATE UNIQUE INDEX "profiles_user_id_unique" on "profiles"("user_id");

CREATE INDEX "promo_code_redemptions_promo_code_id_user_id_index" on "promo_code_redemptions"(
  "promo_code_id",
  "user_id"
);

CREATE UNIQUE INDEX "promo_codes_code_unique" on "promo_codes"("code");

CREATE INDEX "promo_codes_is_active_index" on "promo_codes"("is_active");

CREATE UNIQUE INDEX "promo_redemptions_intent_unique" on "promo_code_redemptions"(
  "payment_intent_id"
);

CREATE UNIQUE INDEX "roles_name_guard_name_unique" on "roles"(
  "name",
  "guard_name"
);

CREATE INDEX "saved_item_share_links_expiry_index" on "saved_item_share_links"(
  "expires_at",
  "revoked_at"
);

CREATE INDEX "saved_item_share_links_saved_revoked_index" on "saved_item_share_links"(
  "saved_item_id",
  "revoked_at"
);

CREATE UNIQUE INDEX "saved_item_share_links_token_hash_unique" on "saved_item_share_links"(
  "token_hash"
);

CREATE UNIQUE INDEX "saved_item_share_links_uuid_unique" on "saved_item_share_links"(
  "uuid"
);

CREATE INDEX "saved_items_user_deleted_updated_idx" on "saved_items"(
  "user_id",
  "deleted_at",
  "updated_at",
  "id"
);

CREATE INDEX "saved_items_user_folder_index" on "saved_items"(
  "user_id",
  "folder"
);

CREATE INDEX "saved_items_user_grade_index" on "saved_items"(
  "user_id",
  "grade_label"
);

CREATE INDEX "saved_items_user_last_opened_index" on "saved_items"(
  "user_id",
  "last_opened_at"
);

CREATE INDEX "saved_items_user_status_updated_index" on "saved_items"(
  "user_id",
  "status",
  "updated_at"
);

CREATE INDEX "saved_items_user_subject_index" on "saved_items"(
  "user_id",
  "subject_name"
);

CREATE INDEX "saved_items_user_type_updated_index" on "saved_items"(
  "user_id",
  "item_type",
  "updated_at"
);

CREATE INDEX "saved_items_user_type_uuid_index" on "saved_items"(
  "user_id",
  "item_type",
  "uuid"
);

CREATE INDEX "saved_items_user_visibility_updated_index" on "saved_items"(
  "user_id",
  "visibility",
  "updated_at"
);

CREATE UNIQUE INDEX "saved_items_uuid_unique" on "saved_items"("uuid");

CREATE INDEX "search_documents_category_index" on "search_documents"(
  "category"
);

CREATE UNIQUE INDEX "search_documents_document_key_unique" on "search_documents"(
  "document_key"
);

CREATE INDEX "search_documents_locale_index" on "search_documents"("locale");

CREATE INDEX "search_documents_locale_title_index" on "search_documents"(
  "locale",
  "title"
);

CREATE INDEX "search_documents_owner_scope_index" on "search_documents"(
  "owner_id",
  "category",
  "status"
);

CREATE INDEX "search_documents_published_at_index" on "search_documents"(
  "published_at"
);

CREATE INDEX "search_documents_scope_index" on "search_documents"(
  "locale",
  "category",
  "visibility",
  "status"
);

CREATE INDEX "search_documents_searchable_index" on "search_documents"(
  "searchable_type",
  "searchable_id"
);

CREATE INDEX "search_documents_searchable_type_index" on "search_documents"(
  "searchable_type"
);

CREATE INDEX "search_documents_source_updated_at_index" on "search_documents"(
  "source_updated_at"
);

CREATE INDEX "search_documents_status_index" on "search_documents"("status");

CREATE INDEX "search_documents_status_updated_index" on "search_documents"(
  "status",
  "source_updated_at"
);

CREATE INDEX "search_documents_visibility_index" on "search_documents"(
  "visibility"
);

CREATE INDEX "sessions_last_activity_index" on "sessions"("last_activity");

CREATE INDEX "sessions_user_id_index" on "sessions"("user_id");

CREATE INDEX "sessions_user_id_last_activity_index" on "sessions"(
  "user_id",
  "last_activity"
);

CREATE UNIQUE INDEX "social_accounts_provider_provider_id_unique" on "social_accounts"(
  "provider",
  "provider_id"
);

CREATE INDEX "subscriptions_status_index" on "subscriptions" ("status");

CREATE INDEX "subscriptions_user_id_status_index" on "subscriptions" ("user_id", "status");

CREATE INDEX "subscriptions_user_recent_idx" on "subscriptions" ("user_id", "id");

CREATE INDEX "subscriptions_user_status_period_idx" on "subscriptions" ("user_id", "status", "current_period_ends_at", "id");

CREATE INDEX "support_assignments_ticket_id_created_at_index" on "support_assignments"(
  "ticket_id",
  "created_at"
);

CREATE UNIQUE INDEX "support_attachments_uuid_unique" on "support_attachments"(
  "uuid"
);

CREATE INDEX "support_canned_replies_is_active_index" on "support_canned_replies"(
  "is_active"
);

CREATE UNIQUE INDEX "support_feedback_ticket_id_unique" on "support_feedback"(
  "ticket_id"
);

CREATE INDEX "support_messages_ticket_created_index" on "support_messages"(
  "ticket_id",
  "created_at"
);

CREATE INDEX "support_messages_type_index" on "support_messages"("type");

CREATE INDEX "support_participants_presence_index" on "support_participants"(
  "ticket_id",
  "user_id",
  "last_seen_at"
);

CREATE INDEX "support_participants_role_index" on "support_participants"(
  "role"
);

CREATE UNIQUE INDEX "support_participants_ticket_id_user_id_unique" on "support_participants"(
  "ticket_id",
  "user_id"
);

CREATE INDEX "support_participants_user_id_last_read_at_index" on "support_participants"(
  "user_id",
  "last_read_at"
);

CREATE INDEX "support_tickets_assignee_last_msg_idx" on "support_tickets"(
  "assigned_admin_id",
  "last_message_at",
  "id"
);

CREATE INDEX "support_tickets_category_key_index" on "support_tickets"(
  "category_key"
);

CREATE INDEX "support_tickets_last_staff_message_at_index" on "support_tickets"(
  "last_staff_message_at"
);

CREATE INDEX "support_tickets_last_user_message_at_index" on "support_tickets"(
  "last_user_message_at"
);

CREATE INDEX "support_tickets_locale_index" on "support_tickets"("locale");

CREATE UNIQUE INDEX "support_tickets_number_unique" on "support_tickets"(
  "number"
);

CREATE UNIQUE INDEX "support_tickets_public_id_unique" on "support_tickets"(
  "public_id"
);

CREATE INDEX "support_tickets_source_index" on "support_tickets"("source");

CREATE INDEX "support_tickets_status_index" on "support_tickets"("status");

CREATE INDEX "support_tickets_status_key_index" on "support_tickets"(
  "status_key"
);

CREATE INDEX "support_tickets_user_last_msg_idx" on "support_tickets"(
  "user_id",
  "last_message_at",
  "id"
);

CREATE INDEX "support_tickets_user_status_last_msg_idx" on "support_tickets"(
  "user_id",
  "status_key",
  "last_message_at",
  "id"
);

CREATE UNIQUE INDEX "uq_online_quiz_answers_unique" on "online_quiz_answers"(
  "room_id",
  "participant_id",
  "question_index"
);

CREATE UNIQUE INDEX "uq_online_quiz_room_players_room_participant" on "online_quiz_room_players"(
  "room_id",
  "participant_id"
);

CREATE UNIQUE INDEX "uq_online_quiz_room_question_stats_room_question" on "online_quiz_room_question_stats"(
  "room_id",
  "question_index"
);

CREATE UNIQUE INDEX "uq_online_quiz_subjects_user_slug" on "online_quiz_subjects"(
  "user_id",
  "slug"
);

CREATE UNIQUE INDEX "user_devices_session_id_unique" on "user_devices"(
  "session_id"
);

CREATE INDEX "user_devices_user_id_revoked_at_index" on "user_devices"(
  "user_id",
  "revoked_at"
);

CREATE INDEX "user_recent_searches_lookup_index" on "user_recent_searches"(
  "user_id",
  "locale",
  "last_used_at"
);

CREATE UNIQUE INDEX "user_recent_searches_unique" on "user_recent_searches"(
  "user_id",
  "locale",
  "query_hash"
);

CREATE INDEX "user_recent_searches_user_recent_idx" on "user_recent_searches" ("user_id", "last_used_at", "id");

CREATE UNIQUE INDEX "users_email_unique" on "users"("email");

CREATE INDEX "users_is_ban_index" on "users"("is_ban");

CREATE INDEX "users_is_verified_index" on "users"("is_verified");

CREATE INDEX "users_locale_index" on "users"("locale");

CREATE INDEX "users_registered_via_index" on "users"("registered_via");

CREATE UNIQUE INDEX "users_username_unique" on "users"("username");

CREATE INDEX "video_lessons_is_published_index" on "video_lessons"(
  "is_published"
);

CREATE INDEX "video_lessons_locale_index" on "video_lessons"("locale");

CREATE UNIQUE INDEX "video_lessons_locale_slug_unique" on "video_lessons"(
  "locale",
  "slug"
);

CREATE UNIQUE INDEX "video_lessons_public_id_unique" on "video_lessons"(
  "public_id"
);

CREATE INDEX "video_lessons_public_listing_idx" on "video_lessons"(
  "locale",
  "is_published",
  "deleted_at",
  "sort_order",
  "published_at",
  "id"
);

CREATE INDEX "video_lessons_published_at_index" on "video_lessons"(
  "published_at"
);

CREATE INDEX "video_lessons_slug_index" on "video_lessons"("slug");

CREATE INDEX "video_lessons_sort_order_index" on "video_lessons"("sort_order");

CREATE INDEX "video_lessons_translation_locale_idx" on "video_lessons" ("translation_key", "locale");

CREATE UNIQUE INDEX "webhook_events_provider_id_external_event_id_unique" on "webhook_events"(
  "provider_id",
  "external_event_id"
);

CREATE INDEX "webhook_events_provider_status_processed_at_index" on "webhook_events"(
  "provider_id",
  "status",
  "processed_at"
);

CREATE INDEX "withdrawals_destination_type_index" on "withdrawals" ("destination_type");

CREATE INDEX "withdrawals_processed_at_index" on "withdrawals" ("processed_at");

CREATE UNIQUE INDEX "withdrawals_public_id_unique" on "withdrawals" ("public_id");

CREATE INDEX "withdrawals_reference_index" on "withdrawals" ("reference");

CREATE INDEX "withdrawals_status_deleted_created_idx" on "withdrawals" ("status", "deleted_at", "created_at");

CREATE INDEX "withdrawals_status_index" on "withdrawals" ("status");

CREATE INDEX "withdrawals_user_recent_idx" on "withdrawals" ("requested_by_id", "created_at", "id");

CREATE INDEX "withdrawals_user_status_idx" on "withdrawals" ("requested_by_id", "status");

PRAGMA foreign_keys=ON;
