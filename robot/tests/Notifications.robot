*** Settings ***
Documentation       Suite for testing notification rules (recipients) in Zaakvolgsysteem.

Library             DateTime
Library             DependencyLibrary
Resource            ../resources/Setup.resource
Resource            ../resources/Mail.resource

Suite Setup         Setup
Test Teardown       Take Screenshot    fullPage=True


*** Variables ***
${RULES_URL}        /team-a/admin/notification-rules
${RULE_FORM}        css=form:has(#event_type)
${PETITION_NAME}    Zaak voor notificatie achtervang
${TEST_RULE_ROW}    css=table tbody tr:has-text("1 dag")


*** Test Cases ***
Notificatieregel Aanmaken Toont Behandelaar Als Ontvanger
    [Documentation]    Nieuwe notificatieregel aanmaken met de standaard ontvanger en controleren dat het overzicht 'Behandelaar' toont.
    [Tags]    tc_reg_notif_01
    Go To    ${RULES_URL}/create
    Fill Notification Rule Form
    Get Checkbox State    id=recipients-primary_assignee    ==    checked
    Submit Notification Rule Form
    Get Text    ${TEST_RULE_ROW}    contains    Behandelaar

Notificatieregel Zonder Ontvanger Geeft Foutmelding
    [Documentation]    Alle ontvangers uitvinken en opslaan geeft de melding 'Kies minstens één ontvanger'.
    [Tags]    tc_reg_notif_02
    Go To    ${RULES_URL}/create
    Fill Notification Rule Form
    Uncheck Checkbox    id=recipients-primary_assignee
    Uncheck Checkbox    id=recipients-secondary_assignee
    Submit Notification Rule Form
    Get Text    id=recipients-error    contains    Kies minstens één ontvanger

Notificatieregel Bewerken Met Behandelaar En Achtervang
    [Documentation]    Bestaande regel bewerken, 'Behandelaar' en 'Achtervang' aanvinken en controleren dat het overzicht beide toont.
    [Tags]    tc_reg_notif_03
    Depends On Test    Notificatieregel Aanmaken Toont Behandelaar Als Ontvanger
    Go To    ${RULES_URL}
    Click    ${TEST_RULE_ROW} >> a[aria-label="Notificatie bewerken"]
    Check Checkbox    id=recipients-primary_assignee
    Check Checkbox    id=recipients-secondary_assignee
    Submit Notification Rule Form
    Get Text    ${TEST_RULE_ROW}    contains    Behandelaar
    Get Text    ${TEST_RULE_ROW}    contains    Achtervang

Voorbeeld Met Alleen Achtervang Bevat Beste Achtervang
    [Documentation]    Voorbeeld tonen met alleen 'Achtervang' aangevinkt; de tekst bevat 'Beste achtervang,'.
    [Tags]    tc_reg_notif_04
    Go To    ${RULES_URL}/create
    Fill Notification Rule Form
    Uncheck Checkbox    id=recipients-primary_assignee
    Check Checkbox    id=recipients-secondary_assignee
    ${preview}=    Get Element By Role    button    name=Voorbeeld tonen
    Click    ${preview}
    Get Text    id=notification-rule-preview    contains    Beste achtervang,

Achtervang Ontvangt Mail Als Gebeurtenis Wordt Vastgelegd
    [Documentation]    Regel 'Ontvangst Woo-verzoek / Vindt plaats / Bij / Achtervang'. Zaak met behandelaar en achtervang;
    ...    zodra de gebeurtenis 'Ontvangst Woo-verzoek' van vandaag is opgeslagen, krijgt alleen de achtervang precies één mail,
    ...    en de dagelijkse taak verstuurt daarna geen tweede mail.
    ...    Let op: de ontvangstdatum op het aanmaakformulier is geen gebeurtenis; de regel rekent alleen vanaf
    ...    gebeurtenissen die via 'Gebeurtenissen en termijnen toevoegen' zijn vastgelegd.
    [Tags]    tc_reg_notif_05
    Clear Mailpit
    Create Rule On Receipt For Secondary Assignee
    Create Woo Petition    ${PETITION_NAME}
    ${secondary_name}=    Assign Primary And Secondary Assignee
    Add Receipt Event For Today
    Wait Until Keyword Succeeds    30s    2s    Mailbox Should Contain Messages    1
    ${mails}=    Get All Mails
    Should Be Equal As Strings    ${mails}[0][To][0][Name]    ${secondary_name}    strip_spaces=True
    Should Contain    ${mails}[0][Subject]    Notificatie voor zaak
    ${mail}=    Search Email    "Beste achtervang"
    Should Contain    ${mail}[Text]    Ontvangst Woo-verzoek
    Should Contain    ${mail}[Text]    Vindt plaats
    # De dagelijkse taak mag dezelfde notificatie niet nog een keer versturen.
    Run Artisan Command    schedule:test    --name=Evaluate Notification Rules
    Mailbox Should Contain Messages    1


*** Keywords ***
Setup
    [Documentation]    Setup for the notification rule tests.
    Seed Database
    Set Browser Timeout    ${BROWSER_TIMEOUT}
    Open App
    Login As User    admin@minvws.nl    admin

Fill Notification Rule Form
    [Documentation]    Fills the required fields of the notification rule form with fixed values.
    Select Options By    id=event_type    index    1
    # Choosing an event reloads part of the form (htmx); wait until that request is done.
    Wait For Load State    networkidle
    ${anchor}=    Get Element By Role    radio    name=Vindt plaats    exact=True
    Click    ${anchor}
    ${timing}=    Get Element By Role    radio    name=Na    exact=True
    Click    ${timing}
    Fill Text    id=days    1

Submit Notification Rule Form
    [Documentation]    Submits the notification rule form (create or edit).
    Click    ${RULE_FORM} >> button[type="submit"]

Create Rule On Receipt For Secondary Assignee
    [Documentation]    Creates the rule 'Ontvangst Woo-verzoek / Vindt plaats / Bij', sent only to the secondary assignee.
    Go To    ${RULES_URL}/create
    Select Options By    id=event_type    label    Ontvangst Woo-verzoek
    Wait For Load State    networkidle
    ${anchor}=    Get Element By Role    radio    name=Vindt plaats    exact=True
    Click    ${anchor}
    ${timing}=    Get Element By Role    radio    name=Bij    exact=True
    Click    ${timing}
    Uncheck Checkbox    id=recipients-primary_assignee
    Check Checkbox    id=recipients-secondary_assignee
    Submit Notification Rule Form
    Check For Notification    Opgeslagen

Create Woo Petition
    [Documentation]    Creates a Woo request in team A and opens it.
    [Arguments]    ${name}
    Go To    /team-a/petitions
    Click    id=petitions-create-woo_verzoek
    ${has_category}=    Get Element Count    id=petition-category-id
    IF    ${has_category} > 0    Select Options By    id=petition-category-id    index    1
    Type Text    id=name    ${name}
    Click    text=Aanmaken
    Check For Notification    Opgeslagen
    Go To    /team-a/petitions
    ${row}=    Get Element By Role    row    name=${name}
    Click    ${row}

Assign Primary And Secondary Assignee
    [Documentation]    Assigns a primary assignee and then a different secondary assignee on the open petition.
    ${primary}=    Get Element By Role    link    name=Behandelaar Bewerken
    Click    ${primary}
    Select Options By    select#user-id    index    1
    ${assign}=    Get Element By Role    button    name=Wijs toe
    Click    ${assign}
    Get Element Count    div#assign-primary-block div.petition-property__content >> text=-    equals    0
    ${secondary}=    Get Element By Role    link    name=Achtervang Bewerken
    Click    ${secondary}
    Select Options By    select#user-id    index    1
    ${save}=    Get Element By Role    button    name=Wijs toe
    Click    ${save}
    Get Element Count    div#assign-secondary-block div.petition-property__content >> text=-    equals    0
        ${secondary_name}=    Get Text    div#assign-secondary-block div.petition-property__content
    RETURN    ${secondary_name}

Add Receipt Event For Today
    [Documentation]    Registers the event 'Ontvangst Woo-verzoek' with today's date on the open petition and saves it.
    # De knop 'Termijnen beheren v2' is alleen zichtbaar met TERM_ENGINE_V2_ENABLED=true; die staat in de
    # robot-omgeving uit. Daarom gaat de test via de URL naar de wizard. Zodra V2 aanstaat: klik op de knop.
    ${petition_url}=    Get Url
    Go To    ${petition_url}/petition-events/start
    Click    css=#petition-events-menu a:has-text("Ontvangst Woo-verzoek")
    ${today}=    Get Current Date    result_format=%Y-%m-%d
    Fill Text    id=date    ${today}
    Click    css=form:has(#date) button[type="submit"]
    Click    text=Opslaan en afronden

