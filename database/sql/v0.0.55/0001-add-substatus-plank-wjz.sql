DO $$

DECLARE

    petition_type_row RECORD;
    new_order INTEGER;

BEGIN

    -- Every WJZ bezwaar en beroep petition type that has an "Inname" (intake) status
    FOR petition_type_row IN
        SELECT DISTINCT "petition_types"."id"
        FROM "petition_types"
        JOIN "departments" ON "departments"."id" = "petition_types"."department_id"
        JOIN "petition_statuses" ON "petition_statuses"."petition_type_id" = "petition_types"."id"
        WHERE "departments"."slug" = 'wjz-bb'
          AND "petition_statuses"."status_group" = 'intake'
    LOOP

        -- Skip when the petition type already has the status
        IF EXISTS (
            SELECT 1
            FROM "petition_statuses"
            WHERE "petition_type_id" = petition_type_row."id"
              AND "status" = 'Plank'
        ) THEN
            CONTINUE;
        END IF;

        -- Place the status right after the last intake status
        SELECT MAX("order") + 1
        FROM "petition_statuses"
        WHERE "petition_type_id" = petition_type_row."id"
          AND "status_group" = 'intake'
        INTO new_order;

        -- Move the following statuses one place down
        UPDATE "petition_statuses"
        SET "order" = "order" + 1, "updated_at" = NOW()
        WHERE "petition_type_id" = petition_type_row."id"
          AND "order" >= new_order;

        -- Add the status with the same group and color as "Toebedeling"
        INSERT INTO "petition_statuses" ("id", "petition_type_id", "order", "status_group", "bg_color", "status", "created_at", "updated_at") VALUES
        (gen_random_uuid(), petition_type_row."id", new_order, 'intake', '#FFDEEB', 'Plank', NOW(), NOW());

    END LOOP;

END $$;
