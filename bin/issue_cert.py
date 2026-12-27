#!/usr/bin/env python3
"""Sigil certificate issuance driver (ADR-005/ADR-006).

Builds an X.509 certificate whose signature is produced INSIDE a PKCS#11
token — the CA (or self-signing) private key never leaves it. Invoked by
the Symfony app (Certificate module) with a JSON request on stdin; emits a
JSON response on stdout. PINs travel only via that stdin JSON: never argv,
never disk.

Request:
{
  "mode": "ca-selfsign" | "issue" | "crl",
  "profile": "ca" | "signer" | "seal" | "tsa",   // optional, defaults from mode
  "module": "/usr/lib/libkryoptic_pkcs11.so",
  "signer": {"token_label": "...", "key_label": "...", "pin": "..."},
  "subject": {"common_name": "...", "organization_name": "...",
              "organizational_unit_name": "...", "country_name": "BG"},
  "validity_days": 365,
  "subject_algorithm": <driver spec v1>,  // the suite the subject's key is
  "issuer_algorithm": <driver spec v1>,   // optional: the SIGNER key's suite;
                                          // read off the key itself when absent
  // mode=issue only:
  "issuer_cert_pem": "-----BEGIN CERTIFICATE-----...",
  "subject_pubkey": {"token_label": "...", "key_label": "..."},
  "crl_url": "https://.../crl/<slug>.crl"   // optional: CRL distribution point
}

Response: {"ok": true, "certificate_pem": "...", "serial_number": "...",
           "subject_dn": "...", "not_before": "...", "not_after": "..."}
or        {"ok": false, "error": "..."}

mode=crl signs an RFC 5280 v2 CRL with the CA key instead (signer = the CA):
{"mode": "crl", "module": "...", "signer": {...}, "issuer_cert_pem": "...",
 "crl_number": 1764331200, "next_update_days": 7,
 "revoked": [{"serial": "<hex>", "revoked_at": "<ISO 8601>",
              "reason": "cessation_of_operation" | "certificate_hold" | null}]}
-> {"ok": true, "crl_b64": "<DER>"}

Both suites come from PHP (SignatureAlgorithmInterface::toDriverSpec, ADR-014)
and nothing here is hard-coded to one: the subject spec shapes the
SubjectPublicKeyInfo (EC named curve, or the ML-DSA OID of RFC 9881 with the raw
public key), the issuer spec picks the signature algorithm and how the TBS is
signed - prehash (digest here, raw CKM_ECDSA in the token) or pure (the token
signs the whole TBS DER, CKM_ML_DSA). Feeding ML-DSA a digest would sign the
wrong bytes, so the mode is never inferred from the key.
"""
import base64
import datetime
import hashlib
import json
import os
import sys

import pkcs11
from pkcs11 import Attribute, KeyType, Mechanism, ObjectClass
from pkcs11.util.ec import encode_ecdsa_signature
from asn1crypto import algos, core, keys, pem, x509
# Registers the ML-DSA OIDs (RFC 9881/9882) in asn1crypto's maps; 1.5.x lacks them.
import pyhanko_certvalidator.asn1_types  # noqa: F401
from asn1crypto import crl as acrl

from sigil_pkcs11 import find_token

# What an omitted spec means - the classical suite - so the driver stays usable
# by hand. The app always sends both.
CLASSICAL = {"spec": "v1", "family": "ecdsa", "parameter_set": "secp384r1", "digest": "sha384",
             "signing_mode": "prehash", "signature_algorithm": "sha384_ecdsa"}
FAMILIES = ("ecdsa", "ml-dsa")

# Key usage per certificate profile. A seal carries non_repudiation
# (contentCommitment) exactly like a signer certificate: that bit expresses the
# signing ENTITY's commitment to the content, and a legal person commits as much
# as a natural one - PAdES verifiers require it either way. What separates a seal
# from a signature is the subject (an organisation, no natural-person attributes)
# and the policy, not the key usage. See ADR-012.
KEY_USAGE = {
    "ca": {"key_cert_sign", "crl_sign"},
    "signer": {"digital_signature", "non_repudiation"},
    "seal": {"digital_signature", "non_repudiation"},
    # RFC 3161 2.3: a TSA certificate carries exactly the timeStamping EKU, critical.
    "tsa": {"digital_signature"},
}


def fail(message: str) -> None:
    json.dump({"ok": False, "error": message}, sys.stdout)
    sys.exit(1)


def name_from(subject: dict) -> x509.Name:
    allowed = ("country_name", "organization_name",
               "organizational_unit_name", "common_name")
    return x509.Name.build(
        {k: v for k, v in subject.items() if k in allowed and v})


ML_DSA_SPECS = {
    1: {"parameter_set": "ML-DSA-44", "signature_algorithm": "mldsa44"},
    2: {"parameter_set": "ML-DSA-65", "signature_algorithm": "mldsa65"},
    3: {"parameter_set": "ML-DSA-87", "signature_algorithm": "mldsa87"},
}


def check_spec(spec: dict) -> dict:
    if spec.get("spec") != "v1" or spec.get("family") not in FAMILIES:
        fail("UnsupportedAlgorithm")
    return spec


def spec_from_key(key) -> dict:
    """The suite an existing signing key belongs to - a CA key has exactly one.

    Used for the issuer when the app does not say: the CA was provisioned with
    whatever suite was active then, and a later switch must not make the app
    sign with the wrong mode.
    """
    if key.key_type == KeyType.EC:
        return CLASSICAL
    if key.key_type == KeyType.ML_DSA:
        return {"spec": "v1", "family": "ml-dsa", "digest": "sha384", "signing_mode": "pure",
                **ML_DSA_SPECS[int(key[Attribute.PARAMETER_SET])]}
    fail("UnsupportedAlgorithm")


def spki_from_token(session, key_label: str, spec: dict) -> keys.PublicKeyInfo:
    """SubjectPublicKeyInfo for the token's public key, shaped by its suite."""
    pub = session.get_key(object_class=ObjectClass.PUBLIC_KEY, label=key_label)
    if spec["family"] == "ecdsa":
        if pub.key_type != KeyType.EC:
            raise ValueError("key/suite mismatch")
        point = core.OctetString.load(pub[Attribute.EC_POINT]).native
        return keys.PublicKeyInfo({
            "algorithm": keys.PublicKeyAlgorithm({
                "algorithm": "ec",
                "parameters": keys.ECDomainParameters(name="named", value=spec["parameter_set"]),
            }),
            "public_key": point,
        })
    # ML-DSA (RFC 9881): algorithm = id-ml-dsa-NN with absent parameters, key = raw bytes.
    if pub.key_type != KeyType.ML_DSA:
        raise ValueError("key/suite mismatch")
    return keys.PublicKeyInfo({
        "algorithm": keys.PublicKeyAlgorithm({"algorithm": spec["signature_algorithm"]}),
        "public_key": core.OctetBitString(pub[Attribute.VALUE]),
    })


def sign_tbs(key, tbs_der: bytes, spec: dict) -> bytes:
    """Sign the TBS in the token, in the suite's mode; returns the DER signature value."""
    if spec["signing_mode"] == "prehash":
        digest = hashlib.new(spec["digest"], tbs_der).digest()
        return encode_ecdsa_signature(key.sign(digest, mechanism=Mechanism.ECDSA))
    # Pure: FIPS 204 over the whole TBS, and the signature is already a plain octet string.
    return key.sign(tbs_der, mechanism=Mechanism.ML_DSA)


def issue_crl(req: dict) -> None:
    """Sign a v2 CRL in the CA's token. The issuer name comes off the CA certificate."""
    _, _, issuer_der = pem.unarmor(req["issuer_cert_pem"].encode())
    issuer_name = x509.Certificate.load(issuer_der)["tbs_certificate"]["subject"]
    now = datetime.datetime.now(datetime.timezone.utc).replace(microsecond=0)

    entries = []
    for item in req["revoked"]:
        entry = {"user_certificate": int(item["serial"], 16),
                 "revocation_date": x509.Time({"utc_time": datetime.datetime.fromisoformat(item["revoked_at"])})}
        # RFC 5280 5.3.1: omit the reason rather than say "unspecified".
        if item.get("reason"):
            entry["crl_entry_extensions"] = [{"extn_id": "crl_reason", "extn_value": item["reason"]}]
        entries.append(entry)

    lib = pkcs11.lib(req["module"])
    signer = req["signer"]
    with find_token(lib, signer["token_label"]).open(user_pin=signer["pin"]) as session:
        key = session.get_key(object_class=ObjectClass.PRIVATE_KEY, label=signer["key_label"])
        spec = spec_from_key(key)
        sig_algo = algos.SignedDigestAlgorithm({"algorithm": spec["signature_algorithm"]})
        # shortcut: no authorityKeyIdentifier (our certificates carry no key identifiers
        # either; verifiers match the CRL by issuer name), add both together if a verifier asks.
        tbs = acrl.TbsCertList({
            "version": "v2",
            "signature": sig_algo,
            "issuer": issuer_name,
            "this_update": x509.Time({"utc_time": now}),
            "next_update": x509.Time({"utc_time": now + datetime.timedelta(days=int(req["next_update_days"]))}),
            "revoked_certificates": entries or None,
            "crl_extensions": [{"extn_id": "crl_number", "extn_value": int(req["crl_number"])}],
        })
        signature = sign_tbs(key, tbs.dump(), spec)

    crl = acrl.CertificateList({"tbs_cert_list": tbs, "signature_algorithm": sig_algo,
                                "signature": core.OctetBitString(signature)})
    json.dump({"ok": True, "crl_b64": base64.b64encode(crl.dump()).decode()}, sys.stdout)


def main() -> None:
    req = json.load(sys.stdin)
    mode = req["mode"]
    if mode == "crl":
        issue_crl(req)
        return
    is_ca = mode == "ca-selfsign"
    if mode not in ("ca-selfsign", "issue"):
        fail(f"unknown mode {mode!r}")

    # The profile picks the key usage set, and is the seam for the extensions a
    # seal will want later (ETSI EN 319 412-3 organizationIdentifier, QCStatements).
    profile = req.get("profile", "ca" if is_ca else "signer")
    if profile not in KEY_USAGE:
        fail(f"unknown profile {profile!r}")

    subject_spec = check_spec(req.get("subject_algorithm", CLASSICAL))
    issuer_spec = check_spec(req["issuer_algorithm"]) if req.get("issuer_algorithm") else None

    lib = pkcs11.lib(req["module"])
    signer = req["signer"]
    token = find_token(lib, signer["token_label"])

    now = datetime.datetime.now(datetime.timezone.utc)
    # Backdated a little, as CAs do: the app checks notBefore on its own clock,
    # and a few seconds of skew must not make a just-issued certificate "not yet
    # usable". Validity still ends validity_days from now.
    not_before = now - datetime.timedelta(minutes=5)
    not_after = now + datetime.timedelta(days=int(req["validity_days"]))
    serial = int.from_bytes(os.urandom(16)) >> 1
    subject = name_from(req["subject"])

    with token.open(user_pin=signer["pin"]) as session:
        key = session.get_key(object_class=ObjectClass.PRIVATE_KEY, label=signer["key_label"])
        if issuer_spec is None:
            issuer_spec = spec_from_key(key)
        sig_algo = algos.SignedDigestAlgorithm({"algorithm": issuer_spec["signature_algorithm"]})

        if is_ca:
            issuer_name = subject
            spki = spki_from_token(session, signer["key_label"], subject_spec)
        else:
            _, _, issuer_der = pem.unarmor(req["issuer_cert_pem"].encode())
            issuer_cert = x509.Certificate.load(issuer_der)
            issuer_name = issuer_cert["tbs_certificate"]["subject"]

            sub_token = find_token(lib, req["subject_pubkey"]["token_label"])
            # public objects only — no PIN for the subject's token
            with sub_token.open() as sub_session:
                spki = spki_from_token(sub_session, req["subject_pubkey"]["key_label"], subject_spec)

        extensions = [
            {"extn_id": "basic_constraints", "critical": True,
             "extn_value": x509.BasicConstraints(
                 {"ca": is_ca} | ({"path_len_constraint": 0} if is_ca else {}))},
            {"extn_id": "key_usage", "critical": True,
             "extn_value": x509.KeyUsage(KEY_USAGE[profile])},
        ]
        if profile == "tsa":
            extensions.append({"extn_id": "extended_key_usage", "critical": True,
                               "extn_value": ["time_stamping"]})
        if req.get("crl_url"):
            extensions.append({"extn_id": "crl_distribution_points", "critical": False, "extn_value": [
                {"distribution_point": {"full_name": [
                    x509.GeneralName(name="uniform_resource_identifier", value=req["crl_url"])]}}]})

        tbs = x509.TbsCertificate({
            "version": "v3",
            "serial_number": serial,
            "signature": sig_algo,
            "issuer": issuer_name,
            "validity": {
                "not_before": x509.Time({"utc_time": not_before}),
                "not_after": x509.Time({"utc_time": not_after}),
            },
            "subject": subject,
            "subject_public_key_info": spki,
            "extensions": extensions,
        })

        signature = sign_tbs(key, tbs.dump(), issuer_spec)

    cert = x509.Certificate({
        "tbs_certificate": tbs,
        "signature_algorithm": sig_algo,
        "signature_value": core.OctetBitString(signature),
    })

    json.dump({
        "ok": True,
        "certificate_pem": pem.armor("CERTIFICATE", cert.dump()).decode(),
        "serial_number": format(serial, "x"),
        "subject_dn": subject.human_friendly,
        "not_before": not_before.isoformat(),
        "not_after": not_after.isoformat(),
    }, sys.stdout)


if __name__ == "__main__":
    try:
        main()
    except pkcs11.exceptions.MechanismInvalid:
        # The token does not implement the suite's mechanism.
        fail("UnsupportedAlgorithm")
    except Exception as exc:  # noqa: BLE001 — boundary: report the type ONLY.
        # The exception message can echo input (e.g. the PIN) and this string is
        # audit-logged by CertificateIssuer, so report only the class name -
        # never {exc} - on any stream. Type names (PinIncorrect, NoSuchToken,
        # ...) are informative enough for the audit trail.
        fail(type(exc).__name__)
