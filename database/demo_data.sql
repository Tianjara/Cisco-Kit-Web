USE cisco_kits;
-- Données fictives pour démonstration uniquement. À remplacer par les données validées par la CISCO.
INSERT IGNORE INTO schools(code,name,commune,fokontany,level,director) VALUES
('DEMO-EPP-001','EPP Démonstration Nosifeno','Nosifeno','Centre','EPP','Responsable de démonstration'),
('DEMO-CEG-002','CEG Démonstration Ankazovelo','Ankazovelo','Centre','CEG','Responsable de démonstration'),
('DEMO-EPP-003','EPP Démonstration Ivondro','Ivondro','Centre','EPP','Responsable de démonstration');
INSERT IGNORE INTO kits(reference,name,description,unit,stock_quantity,min_quantity) VALUES
('DEMO-KIT-PRIM','Kit scolaire primaire','Type de kit fictif pour tester le système.','kit',120,20),
('DEMO-KIT-COLL','Kit scolaire collège','Type de kit fictif pour tester le système.','kit',60,10),
('DEMO-FOURN','Lot de fournitures','Lot fictif de fournitures scolaires.','lot',40,8);
INSERT INTO stock_movements(kit_id,movement_type,quantity,movement_date,reference,note,user_id)
SELECT id,'ENTREE',120,CURRENT_DATE,'DEMO-RECEPTION-001','Réception fictive pour démonstration', (SELECT id FROM users WHERE username='admin') FROM kits WHERE reference='DEMO-KIT-PRIM' AND NOT EXISTS(SELECT 1 FROM stock_movements WHERE reference='DEMO-RECEPTION-001');
INSERT INTO stock_movements(kit_id,movement_type,quantity,movement_date,reference,note,user_id)
SELECT id,'ENTREE',60,CURRENT_DATE,'DEMO-RECEPTION-002','Réception fictive pour démonstration', (SELECT id FROM users WHERE username='admin') FROM kits WHERE reference='DEMO-KIT-COLL' AND NOT EXISTS(SELECT 1 FROM stock_movements WHERE reference='DEMO-RECEPTION-002');
INSERT INTO stock_movements(kit_id,movement_type,quantity,movement_date,reference,note,user_id)
SELECT id,'ENTREE',40,CURRENT_DATE,'DEMO-RECEPTION-003','Réception fictive pour démonstration', (SELECT id FROM users WHERE username='admin') FROM kits WHERE reference='DEMO-FOURN' AND NOT EXISTS(SELECT 1 FROM stock_movements WHERE reference='DEMO-RECEPTION-003');
