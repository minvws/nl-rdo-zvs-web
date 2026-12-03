ALTER TABLE "notification_rules"
    ADD COLUMN "recipients" jsonb NOT NULL DEFAULT '["primary_assignee"]'::jsonb;

UPDATE "notification_rules" SET "recipients" = jsonb_build_array("recipient");

ALTER TABLE "notification_rules" ALTER COLUMN "recipients" DROP DEFAULT;

ALTER TABLE "notification_rules" DROP COLUMN "recipient";

ALTER TABLE "notification_rule_deliveries"
    ADD COLUMN "recipient" varchar(32) NOT NULL DEFAULT 'primary_assignee';

ALTER TABLE "notification_rule_deliveries" ALTER COLUMN "recipient" DROP DEFAULT;

DROP INDEX "notification_rule_deliveries_unique";

CREATE UNIQUE INDEX "notification_rule_deliveries_unique"
    ON "notification_rule_deliveries" (notification_rule_id, petition_id, recipient, anchor_date, trigger_date);
