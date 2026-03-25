CREATE TABLE /*_*/poll_vote (
  poll_vote_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  poll_id VARBINARY(32) NOT NULL,
  poll_user VARBINARY(255) NOT NULL,
  poll_ip VARBINARY(255) NOT NULL,
  poll_answer INT NOT NULL,
  poll_date BINARY(14) NOT NULL,
  PRIMARY KEY (poll_vote_id),
  KEY poll_id_user (poll_id, poll_user),
  KEY poll_id_ip (poll_id, poll_ip),
  KEY poll_id_answer (poll_id, poll_answer),
  KEY poll_date (poll_date)
) /*$wgDBTableOptions*/;
