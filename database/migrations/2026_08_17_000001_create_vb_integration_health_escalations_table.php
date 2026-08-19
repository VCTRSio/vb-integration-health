<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Plugin migrations run on a privileged owner connection and may be re-run
// across installs, so every one MUST be idempotent.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vb_integration_health_escalations')) {
            Schema::create('vb_integration_health_escalations', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('tenant_type');
                $table->uuid('tenant_id')->index();
                $table->string('integration_type')->index();
                $table->string('target_ref')->default('')->index();
                $table->dateTime('episode_started_at');
                $table->dateTime('escalated_at')->nullable();
                $table->dateTime('resolved_at')->nullable()->index();
                $table->timestamps();
            });
        }

        $this->applyRlsAndInvariants();
    }

    /**
     * Assert every guarantee this table must carry that Schema::create alone does
     * not deliver on an upgrade path: fail-closed tenant RLS, postgres ownership,
     * the target_ref default, and the one-open-episode idempotency index.
     *
     * The RLS half is NOT optional boilerplate. VCTRbase runs Postgres RLS
     * fail-closed: the host grants app_user full DML on every table it finds, so a
     * tenant table carrying tenant_type/tenant_id but no ENABLE + policy + FORCE
     * lets one tenant read another tenant's rows. Core's enforce_real_rls sweep
     * never travels with an extracted plugin, so a clean external install is never
     * swept — the migration has to carry the policy itself. The predicate below is
     * copied byte-for-byte from that sweep.
     *
     * Every statement here runs UNCONDITIONALLY (not behind the hasTable guard) and
     * every statement is idempotent, so this block re-asserts the full set of
     * invariants on a fresh create AND on a host that already owns the table from a
     * pre-fix migration — which is why the target_ref default is (re)set here and
     * not only in Schema::create.
     *
     * ONE caveat, deliberately not coded around: the partial unique index below is
     * created with IF NOT EXISTS, which matches on index NAME only and ABORTS if the
     * host already holds duplicate open episodes for one identity. 0.1.0 is the first
     * release, so no such host exists — but this block is "idempotent", not
     * "repairing", and a future upgrade path that can inherit dirty data must
     * de-duplicate before this migration runs.
     */
    private function applyRlsAndInvariants(): void
    {
        $t = 'vb_integration_health_escalations';
        $predicate = <<<'SQL'
            current_setting('app.bypass_rls', true) = '1'
            OR ( (tenant_type)::text = current_setting('app.tenant_type', true)
                 AND (tenant_id)::text = NULLIF(current_setting('app.tenant_id', true), '') )
        SQL;
        DB::unprepared("ALTER TABLE public.{$t} ENABLE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        // USING fences what a tenant can SEE; WITH CHECK fences what it can WRITE.
        // Spelling both out is redundant TODAY — Postgres falls back to USING for the
        // write check when WITH CHECK is omitted — but the fallback is implicit, and
        // core's integration_runs policy (the table this plugin reads) spells both
        // out. Stating it explicitly is what makes a future divergence between the
        // read and write predicates visible instead of silent.
        DB::unprepared(
            "CREATE POLICY {$t}_tenant_isolation ON public.{$t}
             USING ({$predicate})
             WITH CHECK ({$predicate});"
        );
        DB::unprepared("ALTER TABLE public.{$t} FORCE ROW LEVEL SECURITY;");
        DB::unprepared(<<<SQL
            DO \$\$ BEGIN
              IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'app_user') THEN
                EXECUTE 'GRANT SELECT, INSERT, UPDATE, DELETE ON public.{$t} TO app_user';
                EXECUTE 'GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO app_user';
              END IF;
            END \$\$;
        SQL);

        // Explicit ownership. Guardrail: an extracted plugin's table must be owned by
        // postgres so FORCE RLS cannot be bypassed by a table owner other than the
        // superuser the platform expects. Idempotent.
        // Reassert `OWNER TO postgres`. Core's baseline schema gives every tenant
        // table this line so the runtime role (app_user) can never drop the policy
        // or clear the FORCE flag on a table it owns. On the standard substrate
        // migrations already run as `postgres`, so this is a no-op reassertion.
        //
        // Guarded, because Postgres requires the current role to be a MEMBER of the
        // target role to reassign ownership; mere existence is not enough. On a
        // managed host (RDS, Cloud SQL) `postgres` usually EXISTS but the master
        // user is not a member, so a bare ALTER raises `must be able to SET ROLE
        // "postgres"` (42501) and would abort the whole install. RLS is applied
        // FIRST above, so degrading to "isolated but not postgres-owned" is
        // strictly better than aborting.
        DB::unprepared(<<<SQL
            DO \$\$ BEGIN
              IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'postgres') THEN
                IF pg_has_role(current_user, 'postgres', 'MEMBER') THEN
                  EXECUTE 'ALTER TABLE public.{$t} OWNER TO postgres';
                END IF;
              END IF;
            EXCEPTION WHEN insufficient_privilege OR undefined_object THEN
              NULL;
            END \$\$;
        SQL);

        // The target_ref default, reasserted. Schema::create sits behind the
        // hasTable guard, so on a host that already owns the table from a pre-fix
        // migration the column may carry NO default at all — and then the unique
        // index below would be created over a column that an insert omitting
        // target_ref cannot even populate (23502 not-null violation). Setting the
        // default here keeps this unconditional block genuinely self-sufficient.
        // Idempotent: SET DEFAULT is a no-op when the default already matches.
        DB::unprepared("ALTER TABLE public.{$t} ALTER COLUMN target_ref SET DEFAULT '';");

        // THE idempotency mechanism for escalation. At most one OPEN episode per
        // (tenant, integration identity) — this is what lets the sweep run every 15
        // minutes and escalate exactly once per silence episode.
        //
        // target_ref is NOT NULL DEFAULT '' precisely so this index bites: Postgres
        // treats NULLs as distinct in a unique index, so a nullable target_ref would
        // silently permit unlimited duplicate open episodes for every identity that
        // has no target ref.
        DB::unprepared(
            "CREATE UNIQUE INDEX IF NOT EXISTS {$t}_one_open_episode
             ON public.{$t} (tenant_type, tenant_id, integration_type, target_ref)
             WHERE resolved_at IS NULL;"
        );
    }

    public function down(): void
    {
        $t = 'vb_integration_health_escalations';
        DB::unprepared("DROP INDEX IF EXISTS {$t}_one_open_episode;");
        DB::unprepared("ALTER TABLE public.{$t} NO FORCE ROW LEVEL SECURITY;");
        DB::unprepared("DROP POLICY IF EXISTS {$t}_tenant_isolation ON public.{$t};");
        Schema::dropIfExists('vb_integration_health_escalations');
    }
};
