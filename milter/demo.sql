-- Seed the isolated local database once, without resetting existing demo data.
START TRANSACTION;

SET @demo_exists = EXISTS (SELECT 1 FROM domain WHERE domain = 'in.agentj.test');

INSERT INTO policy (policy_name, spam_tag_level, spam_tag2_level, spam_kill_level)
SELECT 'Milter demo', -100, 100, 100 WHERE NOT @demo_exists;
SET @demo_policy = LAST_INSERT_ID();

INSERT INTO domain (domain, srv_smtp, smtp_port, active, transport, policy_id)
SELECT 'in.agentj.test', 'mailpit', 1025, 1, 'smtp:[mailpit]:1025', @demo_policy
WHERE NOT @demo_exists;
SET @demo_domain = LAST_INSERT_ID();

INSERT INTO users (email, domain_id, policy_id, human_authentication_enabled_at)
SELECT 'first@in.agentj.test', @demo_domain, @demo_policy, NULL WHERE NOT @demo_exists
UNION ALL
SELECT 'second@in.agentj.test', @demo_domain, @demo_policy, NULL WHERE NOT @demo_exists;

COMMIT;
