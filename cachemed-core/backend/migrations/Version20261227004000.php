<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261227004000 extends AbstractMigration {
 public function getDescription():string{return 'C Payers: opt-in coverage, adjudication, independent remittance review and immutable evidence; existing claims ledger remains authoritative';}
 public function up(Schema $schema):void {
  $this->addSql(<<<'SQL'
CREATE TABLE cm_cpayers_installations (
 organization_id UUID PRIMARY KEY REFERENCES organizations(id) ON DELETE RESTRICT,
 enabled BOOLEAN NOT NULL DEFAULT TRUE, evidence_ref VARCHAR(120) NOT NULL,
 created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
)
SQL);
  $this->addSql(<<<'SQL'
CREATE TABLE cm_cpayers_installation_events (
 id UUID PRIMARY KEY, organization_id UUID NOT NULL REFERENCES cm_cpayers_installations(organization_id),
 action VARCHAR(8) NOT NULL CHECK(action IN ('enable','pause')),
 evidence_ref VARCHAR(120) NOT NULL, created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
)
SQL);
  $this->addSql(<<<'SQL'
CREATE TABLE cm_cpayers_plans (
 id UUID PRIMARY KEY, organization_id UUID NOT NULL REFERENCES cm_cpayers_installations(organization_id),
 service_code VARCHAR(45) NOT NULL, currency CHAR(3) NOT NULL, max_minor BIGINT NOT NULL CHECK(max_minor BETWEEN 1 AND 1000000000),
 start_date DATE NOT NULL, end_date DATE NOT NULL CHECK(end_date>=start_date),
 terms_ref VARCHAR(120) NOT NULL, authority_ref VARCHAR(120) NOT NULL,
 created_by UUID NOT NULL REFERENCES users(id), approved_by UUID REFERENCES users(id),
 status VARCHAR(16) NOT NULL CHECK(status IN ('draft','active','suspended')),
 created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
 CHECK(approved_by IS NULL OR approved_by<>created_by),
 CHECK(status<>'active' OR approved_by IS NOT NULL),
 UNIQUE(organization_id,id)
)
SQL);
  $this->addSql(<<<'SQL'
CREATE TABLE cm_cpayers_coverage (
 id UUID PRIMARY KEY, organization_id UUID NOT NULL, plan_id UUID NOT NULL,
 patient_id UUID NOT NULL REFERENCES patients(id) ON DELETE RESTRICT,
 requested_by UUID NOT NULL REFERENCES users(id), reviewed_by UUID REFERENCES users(id),
 member_ref VARCHAR(120) NOT NULL,
 evidence_ref VARCHAR(120), status VARCHAR(16) NOT NULL CHECK(status IN ('requested','active','declined','withdrawn','suspended')),
 created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(), reviewed_at TIMESTAMPTZ,
 FOREIGN KEY(organization_id,plan_id) REFERENCES cm_cpayers_plans(organization_id,id),
 CHECK(reviewed_by IS NULL OR reviewed_by<>requested_by),
 CHECK(status<>'active' OR (reviewed_by IS NOT NULL AND evidence_ref IS NOT NULL AND reviewed_at IS NOT NULL)),
 UNIQUE(organization_id,id)
)
SQL);
  $this->addSql(<<<'SQL'
CREATE UNIQUE INDEX cm_cpayers_coverage_live ON cm_cpayers_coverage(organization_id,plan_id,patient_id) WHERE status IN ('requested','active')
SQL);
  $this->addSql('CREATE UNIQUE INDEX cm_cpayers_member_live ON cm_cpayers_coverage(organization_id,plan_id,member_ref) WHERE status=\'active\'');
  $this->addSql(<<<'SQL'
CREATE INDEX cm_cpayers_coverage_patient ON cm_cpayers_coverage(patient_id,organization_id)
SQL);
  $this->addSql(<<<'SQL'
CREATE TABLE cm_cpayers_decisions (
 id UUID PRIMARY KEY, organization_id UUID NOT NULL REFERENCES cm_cpayers_installations(organization_id),
 share_id UUID NOT NULL REFERENCES cm_claim_shares(id), coverage_id UUID,
 sequence INT NOT NULL CHECK(sequence>0),
 decision VARCHAR(24) NOT NULL CHECK(decision IN ('approved','declined','needs_information','reopened')),
 reason VARCHAR(48) NOT NULL, evidence_ref VARCHAR(120) NOT NULL, actor_id UUID NOT NULL REFERENCES users(id),
 amount_minor BIGINT NOT NULL CHECK(amount_minor>=0), currency CHAR(3) NOT NULL,
 created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
 FOREIGN KEY(organization_id,coverage_id) REFERENCES cm_cpayers_coverage(organization_id,id),
 CHECK(decision<>'approved' OR (coverage_id IS NOT NULL AND amount_minor>0)),
 UNIQUE(organization_id,share_id,sequence), UNIQUE(organization_id,id)
)
SQL);
  $this->addSql(<<<'SQL'
CREATE TABLE cm_cpayers_responses (
 id UUID PRIMARY KEY, organization_id UUID NOT NULL REFERENCES cm_cpayers_installations(organization_id),
 decision_id UUID NOT NULL, provider_id UUID NOT NULL REFERENCES organizations(id), actor_id UUID NOT NULL REFERENCES users(id),
 evidence_ref VARCHAR(120) NOT NULL, created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
 FOREIGN KEY(organization_id,decision_id) REFERENCES cm_cpayers_decisions(organization_id,id),
 UNIQUE(organization_id,decision_id)
)
SQL);
  $this->addSql(<<<'SQL'
CREATE TABLE cm_cpayers_remittances (
 id UUID PRIMARY KEY, organization_id UUID NOT NULL REFERENCES cm_cpayers_installations(organization_id),
 share_id UUID NOT NULL REFERENCES cm_claim_shares(id), decision_id UUID NOT NULL,
 proposed_by UUID NOT NULL REFERENCES users(id),
 amount_minor BIGINT NOT NULL CHECK(amount_minor BETWEEN 1 AND 1000000000), currency CHAR(3) NOT NULL,
 external_ref VARCHAR(120) NOT NULL, evidence_ref VARCHAR(120) NOT NULL,
 settled_on DATE NOT NULL, created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
 FOREIGN KEY(organization_id,decision_id) REFERENCES cm_cpayers_decisions(organization_id,id),
 UNIQUE(organization_id,external_ref), UNIQUE(organization_id,id)
)
SQL);
  $this->addSql(<<<'SQL'
CREATE TABLE cm_cpayers_remittance_reviews (
 id UUID PRIMARY KEY, organization_id UUID NOT NULL, remittance_id UUID NOT NULL,
 reviewer_id UUID NOT NULL REFERENCES users(id), decision VARCHAR(12) NOT NULL CHECK(decision IN ('accepted','declined')),
 evidence_ref VARCHAR(120) NOT NULL, created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
 FOREIGN KEY(organization_id,remittance_id) REFERENCES cm_cpayers_remittances(organization_id,id),
 UNIQUE(organization_id,remittance_id)
)
SQL);
  $this->addSql(<<<'SQL'
CREATE TABLE cm_cpayers_receipts (
 organization_id UUID NOT NULL REFERENCES cm_cpayers_installations(organization_id),
 actor_id UUID NOT NULL REFERENCES users(id), client_key VARCHAR(120) NOT NULL,
 digest CHAR(64) NOT NULL, response JSONB NOT NULL, created_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
 PRIMARY KEY(organization_id,actor_id,client_key)
)
SQL);
  $this->addSql(<<<'SQL'
CREATE INDEX cm_cpayers_decision_latest ON cm_cpayers_decisions(organization_id,share_id,sequence DESC)
SQL);
  $this->addSql(<<<'SQL'
CREATE INDEX cm_cpayers_remittance_share ON cm_cpayers_remittances(organization_id,share_id)
SQL);
  $this->addSql(<<<'SQL'
CREATE FUNCTION cm_cpayers_no_rewrite() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION 'C Payers evidence is append-only' USING ERRCODE='23514'; END; $$
SQL);
  $this->addSql(<<<'SQL'
CREATE FUNCTION cm_cpayers_review_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NOT EXISTS (SELECT 1 FROM cm_cpayers_remittances r WHERE r.organization_id=NEW.organization_id AND r.id=NEW.remittance_id AND r.proposed_by<>NEW.reviewer_id) THEN
  RAISE EXCEPTION 'Independent remittance review required' USING ERRCODE='23514';
 END IF;
 RETURN NEW;
END; $$
SQL);
  $this->addSql(<<<'SQL'
CREATE TRIGGER cm_cpayers_review_independent BEFORE INSERT ON cm_cpayers_remittance_reviews FOR EACH ROW EXECUTE FUNCTION cm_cpayers_review_guard()
SQL);
  $this->addSql(<<<'SQL'
CREATE FUNCTION cm_cpayers_claim_receipt_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 -- Non-enrolled payers keep the historical Core workflow unchanged.
 IF EXISTS (SELECT 1 FROM cm_cpayers_installations i WHERE i.organization_id=NEW.payer_organization_id) THEN
  IF NOT EXISTS (
   SELECT 1 FROM cm_cpayers_installations i
   JOIN cm_cpayers_remittances r ON r.organization_id=i.organization_id
   JOIN cm_cpayers_remittance_reviews v ON v.organization_id=r.organization_id AND v.remittance_id=r.id
   JOIN cm_cpayers_decisions d ON d.organization_id=r.organization_id AND d.id=r.decision_id AND d.share_id=r.share_id
   JOIN cm_claim_shares s ON s.id=r.share_id AND s.payer_organization_id=i.organization_id
   JOIN cm_care_claims c ON c.id=s.claim_id
   WHERE i.organization_id=NEW.payer_organization_id AND i.enabled
     AND r.share_id=NEW.claim_share_id AND r.external_ref=NEW.external_reference
     AND r.amount_minor=NEW.amount_cents AND r.currency=c.currency
     AND v.decision='accepted' AND v.reviewer_id=NEW.recorded_by_user_id
     AND v.reviewer_id<>r.proposed_by AND d.decision='approved'
     AND d.sequence=(SELECT MAX(x.sequence) FROM cm_cpayers_decisions x WHERE x.organization_id=i.organization_id AND x.share_id=s.id)
  ) THEN RAISE EXCEPTION 'Reviewed C Payers remittance required' USING ERRCODE='23514'; END IF;
 END IF;
 RETURN NEW;
END; $$
SQL);
  $this->addSql(<<<'SQL'
CREATE TRIGGER cm_cpayers_claim_receipt_gate BEFORE INSERT ON cm_claim_receipts FOR EACH ROW EXECUTE FUNCTION cm_cpayers_claim_receipt_guard()
SQL);
  $this->addSql(<<<'SQL'
CREATE FUNCTION cm_cpayers_decision_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NOT EXISTS (SELECT 1 FROM cm_claim_shares s JOIN cm_care_claims c ON c.id=s.claim_id
  JOIN organizations o ON o.id=NEW.organization_id
  WHERE s.id=NEW.share_id AND s.payer_organization_id=NEW.organization_id
  AND ((o.type='government' AND s.payer_type='statutory') OR (o.type='insurer' AND s.payer_type='insurer'))
  AND s.amount_cents=NEW.amount_minor AND c.currency=NEW.currency
  AND (NEW.coverage_id IS NULL OR EXISTS (SELECT 1 FROM cm_cpayers_coverage x WHERE x.organization_id=NEW.organization_id AND x.id=NEW.coverage_id AND x.patient_id=c.patient_id))) THEN
  RAISE EXCEPTION 'C Payers claim or coverage scope mismatch' USING ERRCODE='23514';
 END IF;
 RETURN NEW;
END; $$
SQL);
  $this->addSql(<<<'SQL'
CREATE TRIGGER cm_cpayers_decision_scope BEFORE INSERT ON cm_cpayers_decisions FOR EACH ROW EXECUTE FUNCTION cm_cpayers_decision_guard()
SQL);
  $this->addSql(<<<'SQL'
CREATE FUNCTION cm_cpayers_remittance_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NOT EXISTS (SELECT 1 FROM cm_cpayers_decisions d WHERE d.organization_id=NEW.organization_id AND d.id=NEW.decision_id AND d.share_id=NEW.share_id AND d.currency=NEW.currency AND d.decision='approved' AND d.amount_minor>=NEW.amount_minor) THEN
  RAISE EXCEPTION 'C Payers remittance scope mismatch' USING ERRCODE='23514';
 END IF;
 RETURN NEW;
END; $$
SQL);
  $this->addSql(<<<'SQL'
CREATE TRIGGER cm_cpayers_remittance_scope BEFORE INSERT ON cm_cpayers_remittances FOR EACH ROW EXECUTE FUNCTION cm_cpayers_remittance_guard()
SQL);
  $this->addSql(<<<'SQL'
CREATE FUNCTION cm_cpayers_response_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NOT EXISTS (SELECT 1 FROM cm_cpayers_decisions d JOIN cm_claim_shares s ON s.id=d.share_id JOIN cm_care_claims c ON c.id=s.claim_id
  WHERE d.organization_id=NEW.organization_id AND d.id=NEW.decision_id AND c.provider_organization_id=NEW.provider_id AND d.decision IN ('declined','needs_information')) THEN
  RAISE EXCEPTION 'C Payers response scope mismatch' USING ERRCODE='23514';
 END IF;
 RETURN NEW;
END; $$
SQL);
  $this->addSql(<<<'SQL'
CREATE TRIGGER cm_cpayers_response_scope BEFORE INSERT ON cm_cpayers_responses FOR EACH ROW EXECUTE FUNCTION cm_cpayers_response_guard()
SQL);
  foreach(['installation_events','decisions','responses','remittances','remittance_reviews','receipts'] as $name)
   $this->addSql('CREATE TRIGGER cm_cpayers_'.$name.'_immutable BEFORE UPDATE OR DELETE ON cm_cpayers_'.$name.' FOR EACH ROW EXECUTE FUNCTION cm_cpayers_no_rewrite()');
  // Do not allow disabling the governance gate by deleting the activation record.
  $this->addSql('CREATE TRIGGER cm_cpayers_installation_no_delete BEFORE DELETE ON cm_cpayers_installations FOR EACH ROW EXECUTE FUNCTION cm_cpayers_no_rewrite()');
 }
 public function down(Schema $schema):void{throw new \RuntimeException('C Payers financial evidence requires governed retention; automatic rollback prohibited');}
}
