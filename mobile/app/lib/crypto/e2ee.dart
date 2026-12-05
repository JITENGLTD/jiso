import 'dart:convert';
import 'dart:math';
import 'dart:typed_data';

import 'package:cryptography/cryptography.dart';

/// The end-to-end encryption of JiSo.
///
/// This is a faithful port of the crypto of the web client
/// (public/assets/js/crypto.js and public/assets/js/e2e.js). The two
/// clients must agree on the wire format, so every detail below is
/// deliberate:
///
///   - the device identity is an ECDH key pair on P-256;
///   - the shared key is the *raw* ECDH secret (the X coordinate of the
///     shared point) used directly as an AES-GCM-256 key. WebCrypto does
///     the same thing: it applies no key derivation function, so this
///     client must not apply one either;
///   - the body is encrypted with a fresh 12 byte nonce;
///   - the wire format is *standard* base64 (not base64url) for the
///     ciphertext and the nonce;
///   - the fingerprint of a public key is the Java style hash of
///     {"crv","kty","x","y"} in exactly that order.
class E2ee {
  const E2ee._();

  static final AesGcm _algorithm = AesGcm.with256bits();

  /// The algorithm that is written into the payload of a message.
  static const String algorithmName = 'AES-GCM-256';

  /// Encrypts a body for a peer.
  static Future<EncryptedBody> encrypt(String plaintext, Uint8List key) async {
    final Uint8List nonce = randomBytes(12);
    final SecretBox box = await _algorithm.encrypt(
      SecretKey(key),
      nonce,
      utf8.encode(plaintext),
    );
    final Uint8List combined = Uint8List(
      box.cipherText.length + box.mac.bytes.length,
    )
      ..setAll(0, box.cipherText)
      ..setAll(box.cipherText.length, box.mac.bytes);
    return EncryptedBody(
      ciphertext: base64.encode(combined),
      nonce: base64.encode(nonce),
    );
  }

  /// Decrypts a body that arrived from a peer.
  static Future<String> decrypt(EncryptedBody payload, Uint8List key) async {
    final Uint8List nonce = base64.decode(payload.nonce);
    final Uint8List data = base64.decode(payload.ciphertext);
    if (data.length < 16) {
      throw const FormatException('The encrypted body is too short.');
    }
    final Uint8List cipherText = data.sublist(0, data.length - 16);
    final Uint8List mac = data.sublist(data.length - 16);
    final SecretBox box = SecretBox(
      cipherText,
      nonce: nonce,
      mac: Mac(mac),
    );
    final List<int> plain = await _algorithm.decrypt(SecretKey(key), box);
    return utf8.decode(plain);
  }

  /// The fingerprint of a public key. This is the number the two devices
  /// of a contact compare, so it has to be the same function the web
  /// client uses.
  static String fingerprintOf(Map<String, dynamic> jwk) {
    try {
      final String material = '{"crv":"${jwk['crv']}","kty":"${jwk['kty']}",'
          '"x":"${jwk['x']}","y":"${jwk['y']}"}';
      int hash = 0;
      for (final int unit in material.codeUnits) {
        hash = (hash * 31 + unit) & 0xFFFFFFFF;
      }
      final String hex = hash.toRadixString(16).padLeft(8, '0').toUpperCase();
      return hex.substring(0, 4) + ' ' + hex.substring(4, 8);
    } catch (_) {
      return '0000 0000';
    }
  }

  /// The safety number of a contact: the two fingerprints, sorted.
  static String safetyNumber(String ownFingerprint, String peerFingerprint) {
    final List<String> parts = <String>[ownFingerprint, peerFingerprint];
    parts.sort();
    return parts.join(' / ');
  }

  /// Random bytes of the system.
  static Uint8List randomBytes(int length) {
    final Random random = Random.secure();
    final Uint8List bytes = Uint8List(length);
    for (int index = 0; index < length; index++) {
      bytes[index] = random.nextInt(256);
    }
    return bytes;
  }

  /// The public key of a device as the server wants to store it.
  static String encodePublicJwk(Map<String, dynamic> jwk) => jsonEncode(jwk);

  /// Decodes a public key that the server returned. It may be a JSON
  /// string or an object, and the base64url inside it may or may not be
  /// padded.
  static Map<String, dynamic> decodePublicJwk(Object? raw) {
    if (raw is Map) return Map<String, dynamic>.from(raw);
    if (raw is String) {
      final Object? parsed = jsonDecode(raw);
      if (parsed is Map) return Map<String, dynamic>.from(parsed);
    }
    throw const FormatException('The key of the contact is not readable.');
  }

  /// Decodes base64url with or without the padding.
  static Uint8List decodeBase64Url(String text) {
    String normalized = text.replaceAll('-', '+').replaceAll('_', '/');
    while (normalized.length % 4 != 0) {
      normalized = normalized + '=';
    }
    return base64.decode(normalized);
  }
}

/// The encrypted body of a message.
class EncryptedBody {
  const EncryptedBody({required this.ciphertext, required this.nonce});

  /// The standard base64 of the ciphertext with the tag appended.
  final String ciphertext;

  /// The standard base64 of the 12 byte nonce.
  final String nonce;

  /// The payload that is written into body_ciphertext.
  Map<String, dynamic> toPayload() => <String, dynamic>{
        'ciphertext': ciphertext,
        'iv': nonce,
        'alg': E2ee.algorithmName,
      };
}

/// The identity of this device: an ECDH key pair on P-256.
class DeviceIdentity {
  DeviceIdentity({
    required this.privateKey,
    required this.publicX,
    required this.publicY,
  });

  /// Reads the identity that was stored on the phone. The members are
  /// base64url, the same way WebCrypto exports a JWK.
  factory DeviceIdentity.fromJson(Map<String, dynamic> json) {
    return DeviceIdentity(
      privateKey: _P256.fromBytes(E2ee.decodeBase64Url(json['d'] as String)),
      publicX: _P256.fromBytes(E2ee.decodeBase64Url(json['x'] as String)),
      publicY: _P256.fromBytes(E2ee.decodeBase64Url(json['y'] as String)),
    );
  }

  /// Creates a new identity.
  factory DeviceIdentity.generate() {
    final Random random = Random.secure();
    BigInt d;
    do {
      final Uint8List bytes = Uint8List(32);
      for (int index = 0; index < 32; index++) {
        bytes[index] = random.nextInt(256);
      }
      d = _P256.fromBytes(bytes);
    } while (d <= BigInt.zero || d >= P256.n);
    final _Point? point = P256.multiply(d, P256.generator);
    if (point == null) {
      throw StateError('The curve did not return a public point.');
    }
    return DeviceIdentity(
      privateKey: d,
      publicX: point.x,
      publicY: point.y,
    );
  }

  final BigInt privateKey;
  final BigInt publicX;
  final BigInt publicY;

  /// The public half, in the JWK shape that the server stores.
  Map<String, dynamic> get publicJwk => <String, dynamic>{
        'kty': 'EC',
        'crv': 'P-256',
        'x': _base64Url(publicX),
        'y': _base64Url(publicY),
      };

  /// The whole key pair. It never leaves the phone.
  Map<String, dynamic> get privateJwk => <String, dynamic>{
        ...publicJwk,
        'd': _base64Url(privateKey),
      };

  /// The form that is written into the keychain.
  Map<String, dynamic> toJson() => <String, dynamic>{
        'd': _base64Url(privateKey),
        'x': _base64Url(publicX),
        'y': _base64Url(publicY),
      };

  /// The fingerprint of the own public key.
  String get fingerprint => E2ee.fingerprintOf(publicJwk);

  /// Derives the shared key with a peer.
  ///
  /// The result is the raw ECDH secret: the X coordinate of the shared
  /// point. WebCrypto hands exactly these bytes to AES-GCM, so the two
  /// clients read each other's messages.
  Uint8List sharedKeyWith(Map<String, dynamic> peerJwk) {
    final Uint8List px = E2ee.decodeBase64Url(peerJwk['x'] as String);
    final Uint8List py = E2ee.decodeBase64Url(peerJwk['y'] as String);
    final _Point peer = _Point(_P256.fromBytes(px), _P256.fromBytes(py));
    if (!P256.isOnCurve(peer)) {
      throw const FormatException('The key of the contact is not valid.');
    }
    final _Point? shared = P256.multiply(privateKey, peer);
    if (shared == null) {
      throw const FormatException('The key of the contact is not valid.');
    }
    return _P256.toBytes(shared.x, 32);
  }
}

/// The curve NIST P-256 (secp256r1).
class P256 {
  const P256._();

  static final BigInt p = BigInt.parse(
    'FFFFFFFF00000001000000000000000000000000FFFFFFFFFFFFFFFFFFFFFFFF',
    radix: 16,
  );
  static final BigInt a = p - BigInt.from(3);
  static final BigInt b = BigInt.parse(
    '5AC635D8AA3A93E7B3EBBD55769886BC651D06B0CC53B0F63BCE3C3E27D2604B',
    radix: 16,
  );
  static final BigInt n = BigInt.parse(
    'FFFFFFFF00000000FFFFFFFFFFFFFFFFBCE6FAADA7179E84F3B9CAC2FC632551',
    radix: 16,
  );
  static final _Point generator = _Point(
    BigInt.parse(
      '6B17D1F2E12C4247F8BCE6E563A440F277037D812DEB33A0F4A13945D898C296',
      radix: 16,
    ),
    BigInt.parse(
      '4FE342E2FE1A7F9B8EE7EB4A7C0F9E162BCE33576B315ECECBB6406837BF51F5',
      radix: 16,
    ),
  );

  /// True when the point lies on the curve.
  static bool isOnCurve(_Point point) {
    final BigInt left = _P256.mod(point.y * point.y);
    final BigInt right = _P256.mod(
      point.x * point.x * point.x + a * point.x + b,
    );
    return left == right;
  }

  /// The point that is k times the given point.
  static _Point? multiply(BigInt k, _Point point) {
    _Point? result;
    _Point? addend = point;
    for (int bit = k.bitLength - 1; bit >= 0; bit--) {
      result = _P256.doublePoint(result);
      if (((k >> bit) & BigInt.one) == BigInt.one) {
        result = _P256.add(result, addend);
      }
    }
    return result;
  }
}

/// The internals of the curve.
class _P256 {
  const _P256._();

  /// Reduces a value into the range of the field.
  static BigInt mod(BigInt value) {
    final BigInt result = value % P256.p;
    return result.isNegative ? result + P256.p : result;
  }

  /// The sum of two points.
  static _Point? add(_Point? first, _Point? second) {
    if (first == null) return second;
    if (second == null) return first;
    if (first.x == second.x) {
      if (mod(first.y + second.y) == BigInt.zero) return null;
      return doublePoint(first);
    }
    final BigInt lambda = mod(
      (second.y - first.y) * mod(second.x - first.x).modInverse(P256.p),
    );
    final BigInt x = mod(lambda * lambda - first.x - second.x);
    final BigInt y = mod(lambda * (first.x - x) - first.y);
    return _Point(x, y);
  }

  /// The double of a point.
  static _Point? doublePoint(_Point? point) {
    if (point == null || point.y == BigInt.zero) return null;
    final BigInt lambda = mod(
      (BigInt.from(3) * point.x * point.x + P256.a) *
          mod(BigInt.from(2) * point.y).modInverse(P256.p),
    );
    final BigInt x = mod(lambda * lambda - BigInt.from(2) * point.x);
    final BigInt y = mod(lambda * (point.x - x) - point.y);
    return _Point(x, y);
  }

  /// Reads a big endian number.
  static BigInt fromBytes(Uint8List bytes) {
    BigInt value = BigInt.zero;
    for (final int byte in bytes) {
      value = (value << 8) | BigInt.from(byte);
    }
    return value;
  }

  /// Writes a big endian number of a fixed length.
  static Uint8List toBytes(BigInt value, int length) {
    final BigInt mask = (BigInt.one << (length * 8)) - BigInt.one;
    BigInt rest = value & mask;
    final Uint8List bytes = Uint8List(length);
    for (int index = length - 1; index >= 0; index--) {
      bytes[index] = (rest & BigInt.from(0xFF)).toInt();
      rest = rest >> 8;
    }
    return bytes;
  }
}

/// A point of the curve in affine coordinates.
class _Point {
  const _Point(this.x, this.y);

  final BigInt x;
  final BigInt y;
}

/// The base64url of a coordinate, without the padding. WebCrypto exports
/// the JWK members in that form, and the fingerprint of a key is built
/// from these strings, so the padding would change the safety number.
String _base64Url(BigInt value) {
  final Uint8List bytes = _P256.toBytes(value, 32);
  return base64Url.encode(bytes).replaceAll('=', '');
}
