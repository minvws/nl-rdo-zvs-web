DO $$

DECLARE

    petition_type_uuid_team_i UUID := 'c5b3d55c-b5e7-4986-a171-7347258a0de5';

BEGIN

    -- Skip when team I does not exist
    IF NOT EXISTS (
        SELECT 1
        FROM "petition_types"
        WHERE "id" = petition_type_uuid_team_i
    ) THEN
        RETURN;
    END IF;

    -- Rename the existing statuses
    UPDATE "petition_statuses"
    SET "status" = 'Zaak in behandeling genomen', "updated_at" = NOW()
    WHERE "id" = 'eb2a5ef7-8218-48cc-a4b3-e9f0b0714492'
      AND "petition_type_id" = petition_type_uuid_team_i;

    UPDATE "petition_statuses"
    SET "status" = 'Start/-preciseringsgesprek gehouden', "updated_at" = NOW()
    WHERE "id" = '99bb6400-4c9f-48bd-a6d6-b9cc223c4b45'
      AND "petition_type_id" = petition_type_uuid_team_i;

    UPDATE "petition_statuses"
    SET "status" = 'Verzoek uitgezet', "updated_at" = NOW()
    WHERE "id" = '897d7e29-a630-46a7-a653-57ac4b6b06cb'
      AND "petition_type_id" = petition_type_uuid_team_i;

    UPDATE "petition_statuses"
    SET "status" = 'Antwoord verzonden', "updated_at" = NOW()
    WHERE "id" = '788272ce-830d-4fec-a3ac-dbac67371658'
      AND "petition_type_id" = petition_type_uuid_team_i;

    -- Add the intake status
    IF NOT EXISTS (
        SELECT 1
        FROM "petition_statuses"
        WHERE "petition_type_id" = petition_type_uuid_team_i
          AND "status_group" = 'intake'
    ) THEN
        INSERT INTO "petition_statuses" ("id", "petition_type_id", "order", "status_group", "bg_color", "status", "created_at", "updated_at") VALUES
        ('cd635373-7c62-4c64-a881-045c9c91d105', petition_type_uuid_team_i, 100, 'intake', '#F8F0FC', 'Ontvangstbevestiging verstuurd', NOW(), NOW());
    END IF;

END $$;
