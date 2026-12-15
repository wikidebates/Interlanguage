-- Private source-wiki table. Provision explicitly only after review.
-- Never grant dependent wikis or web APIs access to this table.
CREATE TABLE /*_*/interlanguage_native_witness (
	inw_page BIGINT UNSIGNED NOT NULL,
	inw_generation BINARY(32) NOT NULL,
	inw_state TINYINT UNSIGNED NOT NULL,
	inw_payload VARBINARY(2048) NULL,
	PRIMARY KEY (inw_page)
) ENGINE=InnoDB;
