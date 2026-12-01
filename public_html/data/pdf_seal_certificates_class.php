<?php
/**
 * PdfSealCertificate - every certificate this site has sealed PDFs with.
 *
 * PdfSeal keeps one live sealing certificate and its key in the sealed
 * setting `pdf_seal_identity`. A certificate expires and is renewed, and a
 * database moved to another site gets a fresh one, so the live value alone
 * cannot answer "did this site seal that PDF?" for an older document. Each
 * mint writes a row here and marks the one before it retired; the row holds
 * the certificate only, which is public. PdfSeal::isOurs() reads it.
 *
 * Rows are written by PdfSeal::provisionIdentity() and by nothing else.
 *
 * @version 1.0
 */
class PdfSealCertificate extends SystemBase {
	public static $prefix = 'psc';
	public static $tablename = 'psc_pdf_seal_certificates';
	public static $access_class = 'config';
	public static $owner_column = false;
	public static $pkey_column = 'psc_pdf_seal_certificate_id';

	public static $field_specifications = array(
		'psc_pdf_seal_certificate_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		// SHA-256 of the certificate's DER bytes, lowercase hex: the identity.
		'psc_fingerprint'   => array('type'=>'varchar(64)', 'required'=>true, 'is_nullable'=>false, 'unique'=>true),
		'psc_certificate'   => array('type'=>'text', 'required'=>true, 'is_nullable'=>false),
		'psc_valid_from'    => array('type'=>'timestamp(6)'),
		'psc_valid_to'      => array('type'=>'timestamp(6)'),
		'psc_minted_time'   => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'psc_retired_time'  => array('type'=>'timestamp(6)'),
	);
}

class MultiPdfSealCertificate extends SystemMultiBase {
	protected static $model_class = 'PdfSealCertificate';
}
