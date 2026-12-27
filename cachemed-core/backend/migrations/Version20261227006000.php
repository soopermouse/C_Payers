<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261227006000 extends AbstractMigration {
 public function getDescription():string{return 'C Payers Europe: country routes, fiscal contracts, reviewed transmissions, private sponsorship and settlement evidence';}
 public function up(Schema $schema):void{
  $this->abortIf(!($this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform),'PostgreSQL required');
  $this->abortIf((int)$this->connection->fetchOne('SHOW server_version_num')<130000,'PostgreSQL 13+ required');
  $ddl=<<<'SQL'
DO $$
BEGIN
 IF (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=current_schema() AND table_name='cm_claim_receipts' AND column_name IN ('payer_organization_id','claim_share_id','external_reference','amount_cents','recorded_by_user_id'))<>5 THEN RAISE EXCEPTION 'Core payer receipt baseline schema mismatch'; END IF;
 IF (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=current_schema() AND table_name='cm_claim_external_receipts' AND column_name IN ('id','provider_organization_id','claim_share_id','external_reference','amount_cents','recorded_by_user_id'))<>6 THEN RAISE EXCEPTION 'Core external receipt baseline schema mismatch'; END IF;
 IF (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=current_schema() AND table_name='cm_care_claims' AND column_name IN ('id','provider_organization_id','encounter_id','patient_id','country_code','service_code','currency','evidence_sha256','attested_by_user_id','created_by_user_id','status'))<>11 THEN RAISE EXCEPTION 'Core care claim baseline schema mismatch'; END IF;
 IF (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=current_schema() AND table_name='cm_claim_shares' AND column_name IN ('id','claim_id','payer_type','payer_organization_id','external_payer_reference','amount_cents','paid_cents'))<>7 THEN RAISE EXCEPTION 'Core claim shares baseline schema mismatch'; END IF;
 IF to_regclass('cm_cpayers_installations') IS NULL OR to_regclass('cm_service_claim_lines') IS NULL OR to_regclass('cm_hospital_stays') IS NULL THEN RAISE EXCEPTION 'Required C Payers, Service Claims, C Hospital baseline migrations missing'; END IF;
END; $$
-- @statement
CREATE TABLE cm_cpeu_routes (
 id UUID PRIMARY KEY,provider_id UUID NOT NULL REFERENCES organizations(id), payer_id UUID REFERENCES organizations(id),
 payer_class VARCHAR(24) NOT NULL CHECK(payer_class IN('public_authority','statutory_insurance','private_insurance','self_pay','private_sponsor')),
 connector VARCHAR(8) NOT NULL,channel VARCHAR(40) NOT NULL,service_country CHAR(2) NOT NULL,payer_country CHAR(2) NOT NULL,
 currency CHAR(3) NOT NULL,payer_display_name VARCHAR(120) NOT NULL,core_payer_type VARCHAR(25) NOT NULL CHECK(core_payer_type IN('statutory','insurer','external_statutory','external_insurer','patient')),core_payer_ref VARCHAR(80),payer_ref VARCHAR(120) NOT NULL,provider_ref VARCHAR(120) NOT NULL,
 jurisdiction_ref VARCHAR(120) NOT NULL,contract_ref VARCHAR(120) NOT NULL,legal_ref VARCHAR(120) NOT NULL,spec_release VARCHAR(120) NOT NULL,
 gateway_ref VARCHAR(120) NOT NULL,receipt_public_key VARCHAR(44) NOT NULL,gateway_actor UUID NOT NULL REFERENCES users(id),mode VARCHAR(12) NOT NULL CHECK(mode IN('gateway','file')),
 enabled BOOLEAN NOT NULL DEFAULT TRUE,created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
 UNIQUE(provider_id,id),CHECK(payer_id IS NULL OR payer_id<>provider_id),CHECK(payer_id IS NULL OR core_payer_ref IS NULL)
)
-- @statement
CREATE UNIQUE INDEX cm_cpeu_active_route_unique ON cm_cpeu_routes(provider_id,connector,channel,payer_ref,contract_ref) WHERE enabled
-- @statement
CREATE TABLE cm_cpeu_route_events(
 id UUID PRIMARY KEY,provider_id UUID NOT NULL,route_id UUID NOT NULL,action VARCHAR(16) NOT NULL,evidence_ref VARCHAR(120) NOT NULL,
 occurred_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),FOREIGN KEY(provider_id,route_id) REFERENCES cm_cpeu_routes(provider_id,id)
)
-- @statement
CREATE TABLE cm_cpeu_subject_bindings(
 id UUID PRIMARY KEY,provider_id UUID NOT NULL,route_id UUID NOT NULL,patient_id UUID NOT NULL REFERENCES patients(id),
 subject_vault_ref VARCHAR(120) NOT NULL,evidence_ref VARCHAR(120) NOT NULL,expires_on DATE NOT NULL,
 revoked_at TIMESTAMPTZ,created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
 FOREIGN KEY(provider_id,route_id) REFERENCES cm_cpeu_routes(provider_id,id),UNIQUE(route_id,subject_vault_ref)
)
-- @statement
CREATE UNIQUE INDEX cm_cpeu_subject_current ON cm_cpeu_subject_bindings(route_id,patient_id) WHERE revoked_at IS NULL
-- @statement
CREATE TABLE cm_cpeu_sponsor_grants(
 id UUID PRIMARY KEY,provider_id UUID NOT NULL,route_id UUID NOT NULL,share_id UUID NOT NULL REFERENCES cm_claim_shares(id),
 patient_id UUID NOT NULL REFERENCES patients(id),owner_id UUID NOT NULL REFERENCES users(id),maximum_minor BIGINT NOT NULL CHECK(maximum_minor>0),
 expires_on DATE NOT NULL,authority_ref VARCHAR(120) NOT NULL,revoked_at TIMESTAMPTZ,created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
 FOREIGN KEY(provider_id,route_id) REFERENCES cm_cpeu_routes(provider_id,id),UNIQUE(route_id,share_id)
)
-- @statement
CREATE TABLE cm_cpeu_contracts(
 id UUID PRIMARY KEY,provider_id UUID NOT NULL,route_id UUID NOT NULL,
 model VARCHAR(24) NOT NULL CHECK(model IN('capitation','global_budget','programme','capacity','performance','per_diem')),
 code_system VARCHAR(40) NOT NULL,national_code VARCHAR(80) NOT NULL,
 starts_on DATE NOT NULL,ends_on DATE NOT NULL CHECK(ends_on>=starts_on),unit_minor BIGINT NOT NULL CHECK(unit_minor BETWEEN 1 AND 1000000000),
 monthly_limit BIGINT NOT NULL CHECK(monthly_limit BETWEEN 1 AND 1000000000),total_limit BIGINT NOT NULL CHECK(total_limit>=monthly_limit),
 terms_ref VARCHAR(120) NOT NULL,created_by UUID NOT NULL REFERENCES users(id),reviewed_by UUID REFERENCES users(id),review_ref VARCHAR(120),
 status VARCHAR(16) NOT NULL DEFAULT 'draft' CHECK(status IN('draft','active','suspended')),created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
 FOREIGN KEY(provider_id,route_id) REFERENCES cm_cpeu_routes(provider_id,id),UNIQUE(provider_id,id),UNIQUE(provider_id,route_id,id),
 CHECK(status<>'active' OR (reviewed_by IS NOT NULL AND reviewed_by<>created_by AND review_ref IS NOT NULL))
)
-- @statement
CREATE TABLE cm_cpeu_tasks(
 id UUID PRIMARY KEY,provider_id UUID NOT NULL,route_id UUID NOT NULL,kind VARCHAR(12) NOT NULL CHECK(kind IN('claim','funding')),
 model VARCHAR(24) NOT NULL,share_id UUID REFERENCES cm_claim_shares(id),case_id UUID REFERENCES care_cases(id),
 contract_id UUID,period CHAR(7),amount_minor BIGINT NOT NULL CHECK(amount_minor BETWEEN 1 AND 1000000000),
 currency CHAR(3) NOT NULL,payload JSONB NOT NULL,digest CHAR(64) NOT NULL,
 previous_id UUID REFERENCES cm_cpeu_tasks(id),revision INT NOT NULL DEFAULT 1 CHECK(revision>0),creator_id UUID NOT NULL REFERENCES users(id),
 reviewer_id UUID REFERENCES users(id),review_ref VARCHAR(120),status VARCHAR(24) NOT NULL DEFAULT 'draft'
 CHECK(status IN('draft','approved','dispatched','transmission_accepted','rejected','withdrawn')),
 created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),updated_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
 FOREIGN KEY(provider_id,route_id) REFERENCES cm_cpeu_routes(provider_id,id),
 FOREIGN KEY(provider_id,route_id,contract_id) REFERENCES cm_cpeu_contracts(provider_id,route_id,id),
 UNIQUE(provider_id,id),UNIQUE(share_id,revision),UNIQUE(contract_id,period,revision),
 CHECK((kind='claim' AND share_id IS NOT NULL AND contract_id IS NULL AND period IS NULL) OR (kind='funding' AND share_id IS NULL AND contract_id IS NOT NULL AND period IS NOT NULL AND case_id IS NULL)),
 CHECK(status IN('draft','withdrawn') OR (reviewer_id IS NOT NULL AND reviewer_id<>creator_id AND review_ref IS NOT NULL))
)
-- @statement
CREATE UNIQUE INDEX cm_cpeu_claim_current ON cm_cpeu_tasks(share_id) WHERE share_id IS NOT NULL AND status NOT IN('rejected','withdrawn')
-- @statement
CREATE UNIQUE INDEX cm_cpeu_funding_current ON cm_cpeu_tasks(contract_id,period) WHERE contract_id IS NOT NULL AND status NOT IN('rejected','withdrawn')
-- @statement
CREATE INDEX cm_cpeu_task_outbox ON cm_cpeu_tasks(provider_id,route_id,status,created_at)
-- @statement
CREATE TABLE cm_cpeu_events(
 id UUID PRIMARY KEY,provider_id UUID NOT NULL,task_id UUID NOT NULL,actor_id UUID NOT NULL REFERENCES users(id),action VARCHAR(32) NOT NULL,
 evidence_ref VARCHAR(120),event_key VARCHAR(120),digest CHAR(64),receipt_body JSONB,receipt_signature VARCHAR(88),occurred_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
 FOREIGN KEY(provider_id,task_id) REFERENCES cm_cpeu_tasks(provider_id,id),UNIQUE(task_id,event_key)
)
-- @statement
CREATE TABLE cm_cpeu_requests(
 organization_id UUID NOT NULL REFERENCES organizations(id),actor_id UUID NOT NULL REFERENCES users(id),client_key VARCHAR(120) NOT NULL,
 digest CHAR(64) NOT NULL,response JSONB NOT NULL,created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),PRIMARY KEY(organization_id,actor_id,client_key)
)
-- @statement
CREATE TABLE cm_cpeu_receipts(
 id UUID PRIMARY KEY,provider_id UUID NOT NULL,task_id UUID NOT NULL,proposed_by UUID NOT NULL REFERENCES users(id),
 external_ref VARCHAR(120) NOT NULL,evidence_ref VARCHAR(120) NOT NULL,settled_date DATE NOT NULL,
 amount_minor BIGINT NOT NULL CHECK(amount_minor BETWEEN 1 AND 1000000000),currency CHAR(3) NOT NULL,
 reviewer_id UUID REFERENCES users(id),review_ref VARCHAR(120),decision VARCHAR(12) NOT NULL DEFAULT 'pending' CHECK(decision IN('pending','accepted','rejected')),
 core_receipt_id UUID REFERENCES cm_claim_external_receipts(id),occurred_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
 FOREIGN KEY(provider_id,task_id) REFERENCES cm_cpeu_tasks(provider_id,id),UNIQUE(provider_id,external_ref),
 CHECK(decision='pending' OR (reviewer_id IS NOT NULL AND reviewer_id<>proposed_by AND review_ref IS NOT NULL)),
 CHECK(core_receipt_id IS NULL OR decision='accepted')
)
-- @statement
CREATE FUNCTION cm_cpeu_no_rewrite() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION 'C Payers evidence is retained' USING ERRCODE='23514'; END; $$
-- @statement
CREATE FUNCTION cm_cpeu_route_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Route history is retained'; END IF;
 IF (to_jsonb(NEW)-'enabled')<>(to_jsonb(OLD)-'enabled') OR (NOT OLD.enabled AND NEW.enabled) THEN RAISE EXCEPTION 'Register a new route revision'; END IF; RETURN NEW; END; $$
-- @statement
CREATE TRIGGER cm_cpeu_route_guard BEFORE UPDATE OR DELETE ON cm_cpeu_routes FOR EACH ROW EXECUTE FUNCTION cm_cpeu_route_guard()
-- @statement
CREATE FUNCTION cm_cpeu_contract_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Contract history is retained'; END IF;
 IF (to_jsonb(NEW)-ARRAY['status','reviewed_by','review_ref'])<>(to_jsonb(OLD)-ARRAY['status','reviewed_by','review_ref']) OR NOT ((OLD.status='draft' AND NEW.status IN('active','suspended')) OR (OLD.status='active' AND NEW.status='suspended' AND NEW.reviewed_by=OLD.reviewed_by AND NEW.review_ref=OLD.review_ref)) THEN RAISE EXCEPTION 'Invalid funding contract transition'; END IF; RETURN NEW; END; $$
-- @statement
CREATE TRIGGER cm_cpeu_contract_guard BEFORE UPDATE OR DELETE ON cm_cpeu_contracts FOR EACH ROW EXECUTE FUNCTION cm_cpeu_contract_guard()
-- @statement
CREATE FUNCTION cm_cpeu_task_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Submission history is retained'; END IF;
 IF (to_jsonb(NEW)-ARRAY['status','reviewer_id','review_ref','updated_at'])<>(to_jsonb(OLD)-ARRAY['status','reviewer_id','review_ref','updated_at']) THEN RAISE EXCEPTION 'Submission payload is immutable'; END IF;
 IF NOT ((OLD.status='draft' AND NEW.status IN('approved','withdrawn')) OR (OLD.status='approved' AND NEW.status IN('dispatched','withdrawn')) OR (OLD.status='dispatched' AND NEW.status IN('transmission_accepted','rejected'))) THEN RAISE EXCEPTION 'Invalid submission transition'; END IF;
 IF OLD.status<>'draft' AND (NEW.reviewer_id IS DISTINCT FROM OLD.reviewer_id OR NEW.review_ref IS DISTINCT FROM OLD.review_ref) THEN RAISE EXCEPTION 'Review is immutable'; END IF; RETURN NEW; END; $$
-- @statement
CREATE TRIGGER cm_cpeu_task_guard BEFORE UPDATE OR DELETE ON cm_cpeu_tasks FOR EACH ROW EXECUTE FUNCTION cm_cpeu_task_guard()
-- @statement
CREATE FUNCTION cm_cpeu_receipt_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Settlement evidence is retained'; END IF;
 IF OLD.decision<>'pending' OR NEW.decision='pending' OR (to_jsonb(NEW)-ARRAY['decision','reviewer_id','review_ref','core_receipt_id'])<>(to_jsonb(OLD)-ARRAY['decision','reviewer_id','review_ref','core_receipt_id']) THEN RAISE EXCEPTION 'Settlement decision is immutable'; END IF; RETURN NEW; END; $$
-- @statement
CREATE TRIGGER cm_cpeu_receipt_guard BEFORE UPDATE OR DELETE ON cm_cpeu_receipts FOR EACH ROW EXECUTE FUNCTION cm_cpeu_receipt_guard()
-- @statement
CREATE FUNCTION cm_cpeu_grant_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Authorization history is retained'; END IF;
 IF OLD.revoked_at IS NOT NULL OR NEW.revoked_at IS NULL OR (to_jsonb(NEW)-'revoked_at')<>(to_jsonb(OLD)-'revoked_at') THEN RAISE EXCEPTION 'Authorization may only be revoked'; END IF; RETURN NEW; END; $$
-- @statement
CREATE TRIGGER cm_cpeu_grant_guard BEFORE UPDATE OR DELETE ON cm_cpeu_sponsor_grants FOR EACH ROW EXECUTE FUNCTION cm_cpeu_grant_guard()
-- @statement
CREATE TRIGGER cm_cpeu_subject_guard BEFORE UPDATE OR DELETE ON cm_cpeu_subject_bindings FOR EACH ROW EXECUTE FUNCTION cm_cpeu_grant_guard()
SQL;
  foreach(explode("\n-- @statement\n",$ddl) as $sql)$this->addSql(trim($sql));
  foreach(['events','route_events','requests'] as $name)$this->addSql('CREATE TRIGGER cm_cpeu_'.$name.'_immutable BEFORE UPDATE OR DELETE ON cm_cpeu_'.$name.' FOR EACH ROW EXECUTE FUNCTION cm_cpeu_no_rewrite()');
 }
 public function down(Schema $schema):void{throw new \RuntimeException('Financial evidence retained; governed decommission required');}
}
