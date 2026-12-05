import unittest
from unittest.mock import patch
import catalog_web_image as image
class DownloadSafety(unittest.TestCase):
 def records(self,*addresses):return [(2,1,6,'',(a,443)) for a in addresses]
 def test_private_and_mixed_dns_are_rejected(self):
  for addresses in [('127.0.0.1',),('10.0.0.1',),('169.254.169.254',),('93.184.216.34','192.168.1.1'),('::1',)]:
   with patch.object(image.socket,'getaddrinfo',return_value=self.records(*addresses)):
    with self.assertRaises(ValueError):image.target('https://images.example/photo.jpg')
 def test_protocol_credentials_and_ports_rejected(self):
  for url in ['http://images.example/a','https://user:pass@images.example/a','https://images.example:8443/a','file:///etc/passwd']:
   with self.assertRaises(ValueError):image.target(url)
 def test_resolved_public_ip_is_passed_to_connection(self):
  with patch.object(image.socket,'getaddrinfo',return_value=self.records('93.184.216.34')):
   parsed,address=image.target('https://images.example/photo.jpg');self.assertEqual(address,'93.184.216.34');self.assertEqual(parsed.hostname,'images.example')
 def test_redirect_is_revalidated_before_second_connection(self):
  class Response:
   status=302
   def getheader(self,key,default=''):return 'https://127.0.0.1/private'
  with patch.object(image.socket,'getaddrinfo',side_effect=[self.records('93.184.216.34'),self.records('127.0.0.1')]),patch.object(image,'Pinned') as connection:
   connection.return_value.getresponse.return_value=Response()
   with self.assertRaises(ValueError):image.download('https://images.example/photo.jpg')
   self.assertEqual(connection.call_count,1)
 def test_oversized_response_is_rejected(self):
  class Response:
   status=200
   def getheader(self,key,default=''):return 'image/jpeg'
   def read(self,size):return b'x'*size
  with patch.object(image.socket,'getaddrinfo',return_value=self.records('93.184.216.34')),patch.object(image,'Pinned') as connection:
   connection.return_value.getresponse.return_value=Response()
   with self.assertRaises(ValueError):image.download('https://images.example/photo.jpg')
if __name__=='__main__':unittest.main()
