-- SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
-- SPDX-License-Identifier: GPL-3.0-or-later
--
-- The dump of a store file that schema version 1 wrote, created by the store
-- at commit af02a4f77 from invented data. Node sw1 was reported with octets 1
-- at 10 and again at 50; port e1 with status UP at 10 and DOWN at 60. The key
-- that signs page tokens was replaced by zeros.
PRAGMA application_id = 1262965318;
PRAGMA user_version = 1;
BEGIN TRANSACTION;
CREATE TABLE meta(key TEXT PRIMARY KEY, value NOT NULL) WITHOUT ROWID;
INSERT INTO meta VALUES('installation_id','429a3af708092cc3b824371786445633');
INSERT INTO meta VALUES('page_token_key',x'0000000000000000000000000000000000000000000000000000000000000000');
INSERT INTO meta VALUES('scopes_position',2);
CREATE TABLE journal(
    position INTEGER PRIMARY KEY,
    recorded_at INTEGER NOT NULL,
    entity_kind TEXT NOT NULL,
    entity_id TEXT NOT NULL,
    operation TEXT NOT NULL,
    prior_revision INTEGER NOT NULL,
    revision INTEGER NOT NULL,
    source_id TEXT NOT NULL,
    principal TEXT NOT NULL,
    request_id TEXT NOT NULL,
    detail BLOB
);
INSERT INTO journal VALUES(1,1798846078417674000,'scope','ks_01mb9s9qehef7v6z6zq2yd6136','create',0,1,'','','',x'0a1d6b735f30316d6239733971656865663776367a367a71327964363133361a0c696e7374616c6c6174696f6e220c696e7374616c6c6174696f6e280130a0fc84dbc8bee4f63138a0fc84dbc8bee4f631');
INSERT INTO journal VALUES(2,1798846078425027000,'scope','ks_01mb9s9qesej5bwgsmsyatfwh4','create',0,1,'','','',x'0a1d6b735f30316d62397339716573656a35627767736d7379617466776834121d6b735f30316d6239733971656865663776367a367a71327964363133361a036c6162220473697465280130f0c686e2c8bee4f63138f0c686e2c8bee4f631');
INSERT INTO journal VALUES(3,1798846078430380000,'source','kc_01mb9s9qeye4288534kk4cbqzr','create',0,1,'','','',x'0a1d6b635f30316d6239733971657965343238383533346b6b346362717a7212037372631a0474657374221d6b735f30316d62397339716573656a35627767736d737961746677683438014801');
INSERT INTO journal VALUES(4,1798846078435294000,'resource','kr_01mb9s9qf3ekws3q1b277k9hej','create',0,1,'kc_01mb9s9qeye4288534kk4cbqzr','','',NULL);
INSERT INTO journal VALUES(5,1798846078435294000,'alias','kr_01mb9s9qf3ekws3q1b277k9hej','create',0,0,'kc_01mb9s9qeye4288534kk4cbqzr','','',x'0a0474657374121d6b635f30316d6239733971657965343238383533346b6b346362717a721a1d6b735f30316d62397339716573656a35627767736d7379617466776834220d746573742e6e65742f4e6f64652a046e616d653203737731401450e0ecebebc8bee4f6315a1d6b725f30316d62397339716633656b7773337131623237376b3968656a');
INSERT INTO journal VALUES(6,1798846078435294000,'resource','kr_01mb9s9qf3ekws3q1b2f0pfwaq','create',0,1,'kc_01mb9s9qeye4288534kk4cbqzr','','',NULL);
INSERT INTO journal VALUES(7,1798846078435294000,'alias','kr_01mb9s9qf3ekws3q1b2f0pfwaq','create',0,0,'kc_01mb9s9qeye4288534kk4cbqzr','','',x'0a0474657374121d6b725f30316d62397339716633656b7773337131623237376b3968656a1a1d6b735f30316d62397339716573656a35627767736d7379617466776834220d746573742e6e65742f506f72742a036b657932026531401450e0ecebebc8bee4f6315a1d6b725f30316d62397339716633656b7773337131623266307066776171');
INSERT INTO journal VALUES(8,1798846078447268000,'resource','kr_01mb9s9qf3ekws3q1b2f0pfwaq','update',1,2,'kc_01mb9s9qeye4288534kk4cbqzr','','',NULL);
CREATE TABLE scope_version(
    scope_id TEXT NOT NULL,
    position INTEGER NOT NULL,
    recorded_at INTEGER NOT NULL,
    parent_id TEXT NOT NULL,
    name TEXT NOT NULL,
    kind TEXT NOT NULL,
    revision INTEGER NOT NULL,
    PRIMARY KEY(scope_id, position)
) WITHOUT ROWID;
INSERT INTO scope_version VALUES('ks_01mb9s9qehef7v6z6zq2yd6136',1,1798846078417674000,'','installation','installation',1);
INSERT INTO scope_version VALUES('ks_01mb9s9qesej5bwgsmsyatfwh4',2,1798846078425027000,'ks_01mb9s9qehef7v6z6zq2yd6136','lab','site',1);
CREATE TABLE source(
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL UNIQUE,
    scope_id TEXT NOT NULL,
    enabled INTEGER NOT NULL,
    definition BLOB NOT NULL
) WITHOUT ROWID;
INSERT INTO source VALUES('kc_01mb9s9qeye4288534kk4cbqzr','src','ks_01mb9s9qesej5bwgsmsyatfwh4',1,x'0a1d6b635f30316d6239733971657965343238383533346b6b346362717a7212037372631a0474657374221d6b735f30316d62397339716573656a35627767736d737961746677683438014801');
CREATE TABLE source_status(
    source_id TEXT PRIMARY KEY,
    phase INTEGER NOT NULL,
    last_success INTEGER NOT NULL DEFAULT 0,
    last_full_sync INTEGER NOT NULL DEFAULT 0,
    last_applied_position INTEGER NOT NULL DEFAULT 0,
    last_error TEXT NOT NULL DEFAULT '',
    scan_generation INTEGER,
    scan_complete INTEGER NOT NULL DEFAULT 0,
    checkpoint BLOB
) WITHOUT ROWID;
INSERT INTO source_status VALUES('kc_01mb9s9qeye4288534kk4cbqzr',5,1000,1000,8,'tls',7,1,x'07');
CREATE TABLE applied_batch(
    source_id TEXT NOT NULL,
    idempotency_key TEXT NOT NULL,
    position INTEGER NOT NULL,
    recorded_at INTEGER NOT NULL,
    PRIMARY KEY(source_id, idempotency_key)
) WITHOUT ROWID;
INSERT INTO applied_batch VALUES('kc_01mb9s9qeye4288534kk4cbqzr','b1',7,1798846078435294000);
INSERT INTO applied_batch VALUES('kc_01mb9s9qeye4288534kk4cbqzr','b2',7,1798846078442304000);
INSERT INTO applied_batch VALUES('kc_01mb9s9qeye4288534kk4cbqzr','b3',8,1798846078447268000);
INSERT INTO applied_batch VALUES('kc_01mb9s9qeye4288534kk4cbqzr','b4',8,1798846078454253000);
CREATE TABLE admin_request(
    idempotency_key TEXT PRIMARY KEY,
    digest BLOB NOT NULL,
    response BLOB NOT NULL,
    recorded_at INTEGER NOT NULL
) WITHOUT ROWID;
INSERT INTO admin_request VALUES('scope--lab',x'0a3c85bb861e772dd2f619febc624f4df38a4520b9ee8f39959b9e21555d2ee3',x'0a640a1d6b735f30316d62397339716573656a35627767736d7379617466776834121d6b735f30316d6239733971656865663776367a367a71327964363133361a036c6162220473697465280130f0c686e2c8bee4f63138f0c686e2c8bee4f63142036c61621002',1798846078425027000);
INSERT INTO admin_request VALUES('source-src',x'2ef04925a43b2734e7742d042c9e9f6a89909b255707b8d47153b8f645a670e6',x'0a4d0a1d6b635f30316d6239733971657965343238383533346b6b346362717a7212037372631a0474657374221d6b735f30316d62397339716573656a35627767736d7379617466776834380148011003',1798846078430380000);
CREATE TABLE used_type(
    type TEXT NOT NULL,
    schema_version TEXT NOT NULL,
    is_relationship INTEGER NOT NULL,
    PRIMARY KEY(type, schema_version)
) WITHOUT ROWID;
INSERT INTO used_type VALUES('test.net/Node','1',0);
INSERT INTO used_type VALUES('test.net/Port','1',0);
CREATE TABLE resource(
    id TEXT PRIMARY KEY,
    type TEXT NOT NULL,
    scope_id TEXT NOT NULL,
    source_id TEXT NOT NULL,
    parent_id TEXT NOT NULL,
    name TEXT NOT NULL,
    lifecycle INTEGER NOT NULL,
    revision INTEGER NOT NULL
) WITHOUT ROWID;
INSERT INTO resource VALUES('kr_01mb9s9qf3ekws3q1b277k9hej','test.net/Node','ks_01mb9s9qesej5bwgsmsyatfwh4','kc_01mb9s9qeye4288534kk4cbqzr','','sw1',1,1);
INSERT INTO resource VALUES('kr_01mb9s9qf3ekws3q1b2f0pfwaq','test.net/Port','ks_01mb9s9qesej5bwgsmsyatfwh4','kc_01mb9s9qeye4288534kk4cbqzr','kr_01mb9s9qf3ekws3q1b277k9hej','e1',1,2);
CREATE TABLE relationship(
    id TEXT PRIMARY KEY,
    type TEXT NOT NULL,
    source_resource TEXT NOT NULL,
    target_resource TEXT NOT NULL,
    discriminator TEXT NOT NULL,
    source_id TEXT NOT NULL,
    lifecycle INTEGER NOT NULL,
    revision INTEGER NOT NULL
) WITHOUT ROWID;
CREATE TABLE version(
    subject TEXT NOT NULL,
    recorded_to INTEGER NOT NULL,
    effective_to INTEGER NOT NULL,
    effective_from INTEGER NOT NULL,
    recorded_from INTEGER NOT NULL,
    position INTEGER NOT NULL,
    confirmed INTEGER NOT NULL,
    lifecycle INTEGER NOT NULL,
    name TEXT NOT NULL,
    parent_id TEXT NOT NULL,
    schema_version TEXT NOT NULL,
    source_id TEXT NOT NULL,
    observation_id TEXT NOT NULL,
    source_time INTEGER NOT NULL,
    PRIMARY KEY(subject, recorded_to, effective_to, effective_from, recorded_from)
) WITHOUT ROWID;
INSERT INTO version VALUES('kr_01mb9s9qf3ekws3q1b277k9hej',9223372036854775807,9223372036854775807,10,1798846078435294000,4,50,1,'sw1','','1','kc_01mb9s9qeye4288534kk4cbqzr','ko_01mb9s9qf3ekws3q1b228gmjmd',10);
INSERT INTO version VALUES('kr_01mb9s9qf3ekws3q1b2f0pfwaq',9223372036854775807,9223372036854775807,10,1798846078435294000,6,60,1,'e1','kr_01mb9s9qf3ekws3q1b277k9hej','1','kc_01mb9s9qeye4288534kk4cbqzr','ko_01mb9s9qf3ekws3q1b2arg72z0',10);
CREATE TABLE fact(
    subject TEXT NOT NULL,
    recorded_to INTEGER NOT NULL,
    effective_to INTEGER NOT NULL,
    facet INTEGER NOT NULL,
    name TEXT NOT NULL,
    effective_from INTEGER NOT NULL,
    recorded_from INTEGER NOT NULL,
    position INTEGER NOT NULL,
    confirmed INTEGER NOT NULL,
    state INTEGER NOT NULL,
    value BLOB,
    source_id TEXT NOT NULL,
    observation_id TEXT NOT NULL,
    schema_path TEXT NOT NULL,
    source_time INTEGER NOT NULL,
    PRIMARY KEY(subject, recorded_to, effective_to, facet, name, effective_from, recorded_from)
) WITHOUT ROWID;
INSERT INTO fact VALUES('kr_01mb9s9qf3ekws3q1b277k9hej',9223372036854775807,9223372036854775807,3,'octets',10,1798846078435294000,4,50,1,x'2001','kc_01mb9s9qeye4288534kk4cbqzr','ko_01mb9s9qf3ekws3q1b228gmjmd','/octets',10);
INSERT INTO fact VALUES('kr_01mb9s9qf3ekws3q1b2f0pfwaq',1798846078447268000,9223372036854775807,3,'status',10,1798846078435294000,6,10,1,x'42025550','kc_01mb9s9qeye4288534kk4cbqzr','ko_01mb9s9qf3ekws3q1b2arg72z0','/status',10);
INSERT INTO fact VALUES('kr_01mb9s9qf3ekws3q1b2f0pfwaq',9223372036854775807,60,3,'status',10,1798846078447268000,8,10,1,x'42025550','kc_01mb9s9qeye4288534kk4cbqzr','ko_01mb9s9qf3ekws3q1b2arg72z0','/status',10);
INSERT INTO fact VALUES('kr_01mb9s9qf3ekws3q1b2f0pfwaq',9223372036854775807,9223372036854775807,3,'mtu',10,1798846078435294000,6,10,1,x'20dc0b','kc_01mb9s9qeye4288534kk4cbqzr','ko_01mb9s9qf3ekws3q1b2arg72z0','/mtu',10);
INSERT INTO fact VALUES('kr_01mb9s9qf3ekws3q1b2f0pfwaq',9223372036854775807,9223372036854775807,3,'status',60,1798846078447268000,8,60,1,x'4204444f574e','kc_01mb9s9qeye4288534kk4cbqzr','ko_01mb9s9qffe06asnfkg4pt29rt','/status',60);
CREATE TABLE alias(
    rowid INTEGER PRIMARY KEY,
    provider TEXT NOT NULL,
    authority TEXT NOT NULL,
    scope_id TEXT NOT NULL,
    resource_type TEXT NOT NULL,
    kind TEXT NOT NULL,
    value TEXT NOT NULL,
    incarnation TEXT NOT NULL,
    resource_id TEXT NOT NULL,
    valid_from INTEGER NOT NULL,
    valid_to INTEGER NOT NULL,
    recorded_from INTEGER NOT NULL,
    recorded_to INTEGER NOT NULL,
    position INTEGER NOT NULL
);
INSERT INTO alias VALUES(1,'test','kc_01mb9s9qeye4288534kk4cbqzr','ks_01mb9s9qesej5bwgsmsyatfwh4','test.net/Node','name','sw1','','kr_01mb9s9qf3ekws3q1b277k9hej',10,9223372036854775807,1798846078435294000,9223372036854775807,5);
INSERT INTO alias VALUES(2,'test','kr_01mb9s9qf3ekws3q1b277k9hej','ks_01mb9s9qesej5bwgsmsyatfwh4','test.net/Port','key','e1','','kr_01mb9s9qf3ekws3q1b2f0pfwaq',10,9223372036854775807,1798846078435294000,9223372036854775807,7);
CREATE INDEX journal_entity ON journal(entity_id, position);
CREATE INDEX journal_recorded ON journal(recorded_at);
CREATE INDEX resource_type ON resource(type, id);
CREATE INDEX resource_scope ON resource(scope_id, id);
CREATE INDEX resource_source ON resource(source_id, lifecycle);
CREATE INDEX resource_sibling ON resource(parent_id, name, type, scope_id);
CREATE UNIQUE INDEX relationship_key
    ON relationship(source_resource, target_resource, type, discriminator, source_id);
CREATE INDEX relationship_forward ON relationship(source_resource, id);
CREATE INDEX relationship_reverse ON relationship(target_resource, id);
CREATE INDEX relationship_type ON relationship(type, id);
CREATE INDEX version_parent ON version(parent_id, subject);
CREATE INDEX version_name ON version(parent_id, name, subject);
CREATE INDEX alias_key ON alias(
    authority, value, kind, provider, resource_type, scope_id, recorded_to, valid_to);
CREATE INDEX alias_resource ON alias(resource_id, recorded_to);
COMMIT;
