<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('contact_messages')) {
            Schema::table('contact_messages', function (Blueprint $table): void {
                $table->index('read_at', 'idx_contact_messages_read_at');
            });
        }

        if (Schema::hasTable('ip_bans')) {
            Schema::table('ip_bans', function (Blueprint $table): void {
                $table->index('expires_at', 'idx_ip_bans_expires_at');
            });
        }

        if (Schema::hasTable('conversations')) {
            Schema::table('conversations', function (Blueprint $table): void {
                $table->index('participant_2_id', 'idx_conversations_participant_2');
            });
        }

        if (Schema::hasTable('notifications')) {
            Schema::table('notifications', function (Blueprint $table): void {
                $table->index(['notifiable_type', 'notifiable_id', 'read_at'], 'idx_notifications_notifiable_read');
                $table->index('created_at', 'idx_notifications_created_at');
            });
        }

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->index('banned_at', 'idx_users_banned_at');
                $table->index('created_at', 'idx_users_created_at');
            });
        }

        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->index(['status', 'currency', 'created_at'], 'idx_payments_status_currency_created');
                $table->index('created_at', 'idx_payments_created_at');
            });
        }

        if (Schema::hasTable('login_histories')) {
            Schema::table('login_histories', function (Blueprint $table): void {
                $table->index(['user_id', 'created_at'], 'idx_login_histories_user_created');
                $table->index('created_at', 'idx_login_histories_created_at');
            });
        }

        if (Schema::hasTable('webhook_deliveries')) {
            Schema::table('webhook_deliveries', function (Blueprint $table): void {
                $table->index(['webhook_endpoint_id', 'created_at'], 'idx_webhook_deliveries_endpoint_created');
                $table->index('created_at', 'idx_webhook_deliveries_created_at');
            });
        }

        if (Schema::hasTable('server_snapshots')) {
            Schema::table('server_snapshots', function (Blueprint $table): void {
                $table->index(['server_id', 'is_online', 'recorded_at'], 'idx_server_snapshots_server_online_recorded');
            });
        }

        if (Schema::hasTable('server_reviews')) {
            Schema::table('server_reviews', function (Blueprint $table): void {
                $table->index(['server_id', 'created_at'], 'idx_server_reviews_server_created');
                $table->index('created_at', 'idx_server_reviews_created_at');
            });
        }

        if (Schema::hasTable('news_comments')) {
            Schema::table('news_comments', function (Blueprint $table): void {
                $table->index(['user_id', 'created_at'], 'idx_news_comments_user_created');
                $table->index('created_at', 'idx_news_comments_created_at');
            });
        }

        if (Schema::hasTable('news_articles')) {
            Schema::table('news_articles', function (Blueprint $table): void {
                $table->index(['status', 'is_pinned', 'published_at'], 'idx_news_articles_status_pinned_published');
                $table->index(['status', 'is_featured', 'published_at'], 'idx_news_articles_status_featured_published');
            });
        }

        if (Schema::hasTable('content_reports')) {
            Schema::table('content_reports', function (Blueprint $table): void {
                $table->index(['reportable_type', 'reportable_id'], 'idx_content_reports_reportable');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('contact_messages')) {
            Schema::table('contact_messages', fn (Blueprint $table) => $table->dropIndex('idx_contact_messages_read_at'));
        }
        if (Schema::hasTable('ip_bans')) {
            Schema::table('ip_bans', fn (Blueprint $table) => $table->dropIndex('idx_ip_bans_expires_at'));
        }
        if (Schema::hasTable('conversations')) {
            Schema::table('conversations', fn (Blueprint $table) => $table->dropIndex('idx_conversations_participant_2'));
        }
        if (Schema::hasTable('notifications')) {
            Schema::table('notifications', function (Blueprint $table): void {
                $table->dropIndex('idx_notifications_notifiable_read');
                $table->dropIndex('idx_notifications_created_at');
            });
        }
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropIndex('idx_users_banned_at');
                $table->dropIndex('idx_users_created_at');
            });
        }
        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->dropIndex('idx_payments_status_currency_created');
                $table->dropIndex('idx_payments_created_at');
            });
        }
        if (Schema::hasTable('login_histories')) {
            Schema::table('login_histories', function (Blueprint $table): void {
                $table->dropIndex('idx_login_histories_user_created');
                $table->dropIndex('idx_login_histories_created_at');
            });
        }
        if (Schema::hasTable('webhook_deliveries')) {
            Schema::table('webhook_deliveries', function (Blueprint $table): void {
                $table->dropIndex('idx_webhook_deliveries_endpoint_created');
                $table->dropIndex('idx_webhook_deliveries_created_at');
            });
        }
        if (Schema::hasTable('server_snapshots')) {
            Schema::table('server_snapshots', fn (Blueprint $table) => $table->dropIndex('idx_server_snapshots_server_online_recorded'));
        }
        if (Schema::hasTable('server_reviews')) {
            Schema::table('server_reviews', function (Blueprint $table): void {
                $table->dropIndex('idx_server_reviews_server_created');
                $table->dropIndex('idx_server_reviews_created_at');
            });
        }
        if (Schema::hasTable('news_comments')) {
            Schema::table('news_comments', function (Blueprint $table): void {
                $table->dropIndex('idx_news_comments_user_created');
                $table->dropIndex('idx_news_comments_created_at');
            });
        }
        if (Schema::hasTable('news_articles')) {
            Schema::table('news_articles', function (Blueprint $table): void {
                $table->dropIndex('idx_news_articles_status_pinned_published');
                $table->dropIndex('idx_news_articles_status_featured_published');
            });
        }
        if (Schema::hasTable('content_reports')) {
            Schema::table('content_reports', fn (Blueprint $table) => $table->dropIndex('idx_content_reports_reportable'));
        }
    }
};
