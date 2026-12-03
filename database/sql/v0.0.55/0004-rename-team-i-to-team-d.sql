UPDATE "departments"
SET "name" = 'Team D Woo-Informatieverzoeken',
    "slug" = 'team-d-woo',
    "config_key" = 'team-d-woo',
    "abbreviation" = 'D',
    "updated_at" = NOW()
WHERE "slug" = 'team-i';
